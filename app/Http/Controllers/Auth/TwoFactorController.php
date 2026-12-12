<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AuthSessionService;
use App\Services\TwoFactor\TotpService;
use App\Services\TwoFactor\TwoFactorChallengeStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class TwoFactorController extends Controller
{
    public function __construct(
        private readonly TotpService $totpService,
        private readonly AuthSessionService $authSessionService,
        private readonly TwoFactorChallengeStore $challengeStore
    ) {
    }

    /**
     * Lấy trạng thái 2FA hiện tại của tài khoản đang đăng nhập.
     */
    public function status(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $enabled = $user->hasEnabledTwoFactorAuthentication();

        return response()->json([
            'enabled' => $enabled,
            'confirmed_at' => $enabled ? optional($user->two_factor_confirmed_at)->toISOString() : null,
            'recovery_codes_remaining' => $enabled ? $user->recoveryCodeCount() : 0,
        ]);
    }

    /**
     * Khởi tạo cấu hình TOTP mới (chưa kích hoạt chính thức cho tới khi confirm OTP).
     */
    public function setup(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasEnabledTwoFactorAuthentication()) {
            throw ValidationException::withMessages([
                'code' => 'Xác thực 2 yếu tố đã được kích hoạt sẵn.',
            ]);
        }

        $this->validateCurrentPasswordIfSet($request, $user);

        $secret = $this->totpService->generateSecret();

        $user->forceFill([
            'two_factor_secret' => Crypt::encryptString($secret),
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_timestep' => null,
        ])->save();

        return response()->json([
            'secret' => $secret,
            'otpauth_uri' => $this->totpService->buildOtpAuthUri($user->email, $secret),
            'message' => 'Quét mã QR hoặc sao chép khóa bí mật vào ứng dụng Authenticator, sau đó nhập mã 6 số để xác nhận.',
        ]);
    }

    /**
     * Xác nhận mã TOTP đầu tiên để chính thức kích hoạt 2FA và sinh 8 mã khôi phục.
     */
    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        $userId = $request->user()->id;

        $result = DB::transaction(function () use ($userId, $validated): array {
            /** @var User|null $lockedUser */
            $lockedUser = User::whereKey($userId)->lockForUpdate()->first();

            if (! $lockedUser || $lockedUser->hasEnabledTwoFactorAuthentication()) {
                return [
                    'status' => 422,
                    'errors' => [
                        'code' => 'Xác thực 2 yếu tố đã được kích hoạt trước đó.',
                    ],
                ];
            }

            if (empty($lockedUser->two_factor_secret)) {
                return [
                    'status' => 422,
                    'errors' => [
                        'code' => 'Vui lòng khởi tạo thiết lập 2FA trước khi xác nhận.',
                    ],
                ];
            }

            $secret = $this->decryptSecret($lockedUser);
            $matchedTimestep = $this->totpService->verifyCode(
                $secret,
                (string) $validated['code'],
                $lockedUser->two_factor_last_timestep
            );

            if ($matchedTimestep === null) {
                return [
                    'status' => 422,
                    'errors' => [
                        'code' => 'Mã OTP không hợp lệ hoặc đã hết hạn.',
                    ],
                ];
            }

            $recovery = $this->totpService->generateRecoveryCodes();

            $lockedUser->forceFill([
                'two_factor_recovery_codes' => json_encode($recovery['hashed']),
                'two_factor_confirmed_at' => now(),
                'two_factor_last_timestep' => $matchedTimestep,
            ])->save();

            return [
                'status' => 200,
                'recovery_codes' => $recovery['plain'],
            ];
        });

        if ($result['status'] !== 200) {
            throw ValidationException::withMessages($result['errors']);
        }

        $request->user()->refresh();

        return response()->json([
            'enabled' => true,
            'recovery_codes' => $result['recovery_codes'],
            'message' => 'Đã kích hoạt xác thực 2 yếu tố. Hãy lưu trữ các mã khôi phục này ở nơi an toàn.',
        ]);
    }

    /**
     * Tắt 2FA (yêu cầu mật khẩu hiện tại và mã OTP hoặc recovery code hợp lệ).
     */
    public function disable(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            throw ValidationException::withMessages([
                'code' => 'Tài khoản chưa bật xác thực 2 yếu tố.',
            ]);
        }

        $this->validateCurrentPasswordIfSet($request, $user);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        $userId = $user->id;

        DB::transaction(function () use ($userId, $validated): void {
            /** @var User|null $lockedUser */
            $lockedUser = User::whereKey($userId)->lockForUpdate()->first();

            if (! $lockedUser || ! $lockedUser->hasEnabledTwoFactorAuthentication()) {
                throw ValidationException::withMessages([
                    'code' => 'Tài khoản chưa bật xác thực 2 yếu tố.',
                ]);
            }

            $secret = $this->decryptSecret($lockedUser);
            $inputCode = (string) $validated['code'];

            $matchedTimestep = $this->totpService->verifyCode(
                $secret,
                $inputCode,
                $lockedUser->two_factor_last_timestep
            );

            $validRecovery = false;
            if ($matchedTimestep === null) {
                $hashedCodes = json_decode((string) $lockedUser->two_factor_recovery_codes, true);
                if (is_array($hashedCodes) && $this->totpService->consumeRecoveryCode($hashedCodes, $inputCode) !== null) {
                    $validRecovery = true;
                }
            }

            if ($matchedTimestep === null && ! $validRecovery) {
                throw ValidationException::withMessages([
                    'code' => 'Mã OTP hoặc mã khôi phục không đúng.',
                ]);
            }

            $lockedUser->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_last_timestep' => null,
            ])->save();
        });

        $user->refresh();
        $this->challengeStore->revokeForUser($user->id);

        return response()->json([
            'enabled' => false,
            'message' => 'Đã tắt xác thực 2 yếu tố.',
        ]);
    }

    /**
     * Tạo lại 8 mã khôi phục mới và vô hiệu hóa toàn bộ mã cũ.
     */
    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            throw ValidationException::withMessages([
                'code' => 'Tài khoản chưa bật xác thực 2 yếu tố.',
            ]);
        }

        $this->validateCurrentPasswordIfSet($request, $user);

        $recovery = $this->totpService->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_recovery_codes' => json_encode($recovery['hashed']),
        ])->save();

        return response()->json([
            'recovery_codes' => $recovery['plain'],
            'message' => 'Đã tạo bộ 8 mã khôi phục mới. Toàn bộ mã cũ đã bị vô hiệu hóa.',
        ]);
    }

    /**
     * Hoàn tất đăng nhập bước 2 bằng OTP TOTP hoặc Recovery Code từ challenge_token.
     */
    public function verifyLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'max:128'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        $plainToken = (string) $validated['challenge_token'];
        $inputCode = (string) $validated['code'];

        try {
            $outcome = $this->challengeStore->withLockedChallenge(
                $plainToken,
                function (string $tokenHash, ?array $challenge) use ($inputCode, $request): array {
                    if ($challenge === null) {
                        return [
                            'status' => 422,
                            'errors' => [
                                'challenge_token' => ['Phiên xác thực 2 bước đã hết hạn. Vui lòng đăng nhập lại.'],
                            ],
                        ];
                    }

                    if ((int) ($challenge['attempts'] ?? 0) >= $this->challengeStore->maxAttempts()) {
                        $this->challengeStore->consume($tokenHash);

                        return [
                            'status' => 429,
                            'message' => 'Bạn đã nhập sai quá số lần quy định. Vui lòng đăng nhập lại.',
                        ];
                    }

                    $dbOutcome = DB::transaction(function () use ($challenge, $inputCode, $request): array {
                        /** @var User|null $user */
                        $user = User::whereKey((int) ($challenge['user_id'] ?? 0))
                            ->lockForUpdate()
                            ->first();

                        if (! $user || ! $user->hasEnabledTwoFactorAuthentication()) {
                            return [
                                'status' => 422,
                                'action' => 'consume',
                                'errors' => [
                                    'challenge_token' => ['Phiên xác thực 2 bước không hợp lệ. Vui lòng đăng nhập lại.'],
                                ],
                            ];
                        }

                        if ($user->is_banned) {
                            $this->authSessionService->revokeAllSessions($user);

                            return [
                                'status' => 422,
                                'action' => 'consume',
                                'errors' => [
                                    'email' => [$this->authSessionService->formatBannedMessage($user)],
                                ],
                            ];
                        }

                        try {
                            $secret = Crypt::decryptString((string) $user->two_factor_secret);
                        } catch (DecryptException $e) {
                            return [
                                'status' => 422,
                                'action' => 'none',
                                'errors' => [
                                    'code' => ['Không thể giải mã cấu hình xác thực 2 yếu tố.'],
                                ],
                            ];
                        }

                        $matchedTimestep = $this->totpService->verifyCode(
                            $secret,
                            $inputCode,
                            $user->two_factor_last_timestep
                        );

                        $usedRecoveryCode = false;

                        if ($matchedTimestep !== null) {
                            $user->forceFill([
                                'two_factor_last_timestep' => $matchedTimestep,
                            ])->save();
                        } else {
                            $hashedCodes = json_decode((string) $user->two_factor_recovery_codes, true);
                            $remainingCodes = is_array($hashedCodes)
                                ? $this->totpService->consumeRecoveryCode($hashedCodes, $inputCode)
                                : null;

                            if ($remainingCodes === null) {
                                return [
                                    'status' => 422,
                                    'action' => 'fail_attempt',
                                    'errors' => [
                                        'code' => ['Mã xác thực không đúng.'],
                                    ],
                                ];
                            }

                            $usedRecoveryCode = true;
                            $user->forceFill([
                                'two_factor_recovery_codes' => json_encode($remainingCodes),
                            ])->save();
                        }

                        $provider = (string) ($challenge['provider'] ?? 'password');
                        $tokenName = match ($provider) {
                            'admin' => 'admin-token',
                            'google' => 'google-auth',
                            'github' => 'github-auth',
                            default => 'api-token',
                        };

                        $signedToken = $this->authSessionService->createSignedToken($user, $tokenName);
                        $freshUser = $user->fresh();

                        return [
                            'status' => 200,
                            'action' => 'consume',
                            'payload' => [
                                'user' => $this->authSessionService->formatAuthUser(
                                    $freshUser,
                                    $request,
                                    $provider === 'admin'
                                ),
                                'token' => $signedToken['plain_text_token'],
                                'signing_key' => $signedToken['signing_key'],
                                'used_recovery_code' => $usedRecoveryCode,
                                'recovery_codes_remaining' => $freshUser->recoveryCodeCount(),
                            ],
                        ];
                    });

                    $action = $dbOutcome['action'] ?? 'none';

                    if ($action === 'consume') {
                        $this->challengeStore->consume($tokenHash);
                    } elseif ($action === 'fail_attempt') {
                        $attemptResult = $this->challengeStore->recordFailedAttempt($tokenHash, $challenge);

                        if ($attemptResult['locked']) {
                            return [
                                'status' => 429,
                                'message' => 'Bạn đã nhập sai quá số lần quy định. Vui lòng đăng nhập lại.',
                            ];
                        }
                    }

                    return $dbOutcome;
                }
            );
        } catch (LockTimeoutException $e) {
            return response()->json([
                'message' => 'Yêu cầu xác thực đang được xử lý. Vui lòng thử lại sau giây lát.',
            ], 429);
        }

        if ($outcome['status'] === 422) {
            throw ValidationException::withMessages($outcome['errors']);
        }

        if ($outcome['status'] === 429) {
            return response()->json([
                'message' => $outcome['message'],
            ], 429);
        }

        return response()->json($outcome['payload']);
    }

    /**
     * Xác thực current_password cho tài khoản có mật khẩu cục bộ (bỏ qua nếu OAuth chưa đặt mật khẩu).
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function validateCurrentPasswordIfSet(Request $request, User $user): void
    {
        if ($user->password === null) {
            return;
        }

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Mật khẩu hiện tại không chính xác.',
            ]);
        }
    }

    /**
     * Giải mã two_factor_secret đã lưu an toàn.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function decryptSecret(User $user): string
    {
        try {
            return Crypt::decryptString((string) $user->two_factor_secret);
        } catch (DecryptException $e) {
            throw ValidationException::withMessages([
                'code' => 'Không thể giải mã khóa bí mật 2FA.',
            ]);
        }
    }
}
