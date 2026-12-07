<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\TwoFactorChallenge;
use App\Models\User;
use App\Services\Auth\AuthSessionService;
use App\Services\TwoFactor\TotpService;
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
        private readonly AuthSessionService $authSessionService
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

        /** @var User $user */
        $user = $request->user();

        if ($user->hasEnabledTwoFactorAuthentication()) {
            throw ValidationException::withMessages([
                'code' => 'Xác thực 2 yếu tố đã được kích hoạt trước đó.',
            ]);
        }

        if (empty($user->two_factor_secret)) {
            throw ValidationException::withMessages([
                'code' => 'Vui lòng khởi tạo thiết lập 2FA trước khi xác nhận.',
            ]);
        }

        $secret = $this->decryptSecret($user);
        $matchedTimestep = $this->totpService->verifyCode(
            $secret,
            (string) $validated['code'],
            $user->two_factor_last_timestep
        );

        if ($matchedTimestep === null) {
            throw ValidationException::withMessages([
                'code' => 'Mã OTP không hợp lệ hoặc đã hết hạn.',
            ]);
        }

        $recovery = $this->totpService->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_recovery_codes' => json_encode($recovery['hashed']),
            'two_factor_confirmed_at' => now(),
            'two_factor_last_timestep' => $matchedTimestep,
        ])->save();

        return response()->json([
            'enabled' => true,
            'recovery_codes' => $recovery['plain'],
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

        $secret = $this->decryptSecret($user);
        $inputCode = (string) $validated['code'];

        $matchedTimestep = $this->totpService->verifyCode(
            $secret,
            $inputCode,
            $user->two_factor_last_timestep
        );

        $validRecovery = false;
        if ($matchedTimestep === null) {
            $hashedCodes = json_decode((string) $user->two_factor_recovery_codes, true);
            if (is_array($hashedCodes) && $this->totpService->consumeRecoveryCode($hashedCodes, $inputCode) !== null) {
                $validRecovery = true;
            }
        }

        if ($matchedTimestep === null && ! $validRecovery) {
            throw ValidationException::withMessages([
                'code' => 'Mã OTP hoặc mã khôi phục không đúng.',
            ]);
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_timestep' => null,
        ])->save();

        TwoFactorChallenge::where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->delete();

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

        // Trả về outcome rồi mới ném ValidationException bên ngoài transaction
        // để không rollback lượt tăng attempts khi người dùng nhập sai mã.
        $outcome = DB::transaction(function () use ($validated, $request) {
            $tokenHash = hash('sha256', (string) $validated['challenge_token']);

            /** @var TwoFactorChallenge|null $challenge */
            $challenge = TwoFactorChallenge::where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (! $challenge || $challenge->consumed_at !== null || $challenge->expires_at->isPast()) {
                return [
                    'status' => 422,
                    'errors' => [
                        'challenge_token' => ['Phiên xác thực 2 bước đã hết hạn. Vui lòng đăng nhập lại.'],
                    ],
                ];
            }

            if ($challenge->attempts >= AuthSessionService::MAX_CHALLENGE_ATTEMPTS) {
                $challenge->forceFill(['consumed_at' => now()])->save();

                return [
                    'status' => 429,
                    'message' => 'Bạn đã nhập sai quá số lần quy định. Vui lòng đăng nhập lại.',
                ];
            }

            /** @var User|null $user */
            $user = User::whereKey($challenge->user_id)->lockForUpdate()->first();

            if (! $user || ! $user->hasEnabledTwoFactorAuthentication()) {
                $challenge->forceFill(['consumed_at' => now()])->save();

                return [
                    'status' => 422,
                    'errors' => [
                        'challenge_token' => ['Phiên xác thực 2 bước không hợp lệ. Vui lòng đăng nhập lại.'],
                    ],
                ];
            }

            if ($user->is_banned) {
                $challenge->forceFill(['consumed_at' => now()])->save();
                $this->authSessionService->revokeAllSessions($user);

                return [
                    'status' => 422,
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
                    'errors' => [
                        'code' => ['Không thể giải mã cấu hình xác thực 2 yếu tố.'],
                    ],
                ];
            }

            $inputCode = (string) $validated['code'];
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
                    $newAttempts = $challenge->attempts + 1;
                    $challenge->attempts = $newAttempts;

                    if ($newAttempts >= AuthSessionService::MAX_CHALLENGE_ATTEMPTS) {
                        $challenge->consumed_at = now();
                        $challenge->save();

                        return [
                            'status' => 429,
                            'message' => 'Bạn đã nhập sai quá số lần quy định. Vui lòng đăng nhập lại.',
                        ];
                    }

                    $challenge->save();

                    return [
                        'status' => 422,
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

            $challenge->forceFill(['consumed_at' => now()])->save();

            $tokenName = match ($challenge->provider) {
                'admin' => 'admin-token',
                'google' => 'google-auth',
                'github' => 'github-auth',
                default => 'api-token',
            };

            $token = $user->createToken($tokenName)->plainTextToken;
            $freshUser = $user->fresh();

            return [
                'status' => 200,
                'payload' => [
                    'user' => $this->authSessionService->formatAuthUser(
                        $freshUser,
                        $request,
                        $challenge->provider === 'admin'
                    ),
                    'token' => $token,
                    'used_recovery_code' => $usedRecoveryCode,
                    'recovery_codes_remaining' => $freshUser->recoveryCodeCount(),
                ],
            ];
        });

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
