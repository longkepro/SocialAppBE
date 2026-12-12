<?php

namespace App\Services\Auth;

use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\TwoFactor\TwoFactorChallengeStore;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthSessionService
{
    public const CHALLENGE_TTL_SECONDS = 300;
    public const MAX_CHALLENGE_ATTEMPTS = 5;

    public function __construct(
        private readonly TwoFactorChallengeStore $challengeStore
    ) {
    }

    /**
     * Định dạng thông báo khóa tài khoản nhất quán từ banned_until.
     */
    public function formatBannedMessage(User $user): string
    {
        $bannedUntilFormatted = 'không xác định';

        if (! empty($user->banned_until)) {
            try {
                $bannedUntilFormatted = Carbon::parse($user->banned_until)->format('d-m-Y H:i:s');
            } catch (\Throwable $e) {
                $bannedUntilFormatted = 'không xác định';
            }
        }

        return __('auth.banned', ['time' => $bannedUntilFormatted]);
    }

    /**
     * Chặn tài khoản đang bị khóa, thu hồi toàn bộ phiên và ném lỗi 422.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function ensureNotBanned(User $user): void
    {
        if (! $user->is_banned) {
            return;
        }

        $this->revokeAllSessions($user);

        throw ValidationException::withMessages([
            'email' => $this->formatBannedMessage($user),
        ]);
    }

    /**
     * Tự động nâng cấp hash cũ (ví dụ bcrypt) sang driver hiện hành (argon2id) khi đăng nhập hợp lệ.
     */
    public function rehashPasswordIfNeeded(User $user, string $plainPassword): void
    {
        if (! $user->is_banned && $user->password !== null && Hash::needsRehash($user->password)) {
            $user->forceFill([
                'password' => Hash::make($plainPassword),
            ])->save();
        }
    }

    /**
     * Thu hồi token Sanctum và vô hiệu hóa toàn bộ phiên thử thách 2FA của user trong O(1).
     */
    public function revokeAllSessions(User $user, ?int $exceptTokenId = null): void
    {
        if ($exceptTokenId !== null) {
            $user->tokens()->where('id', '!=', $exceptTokenId)->delete();
            $user->refreshTokens()
                ->whereNull('revoked_at')
                ->where(function ($query) use ($exceptTokenId) {
                    $query->whereNull('access_token_id')
                        ->orWhere('access_token_id', '!=', $exceptTokenId);
                })
                ->update(['revoked_at' => now()]);
        } else {
            $user->tokens()->delete();
            $user->refreshTokens()
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }

        $this->challengeStore->revokeForUser($user->id);
    }

    /**
     * Tạo phiên thử thách 2FA ngắn hạn trong Redis/Cache (TTL 5 phút, chỉ lưu SHA-256 token_hash).
     *
     * @return array{challenge_token: string, expires_in: int}
     */
    public function createTwoFactorChallenge(User $user, string $provider = 'password', ?string $ipAddress = null): array
    {
        return $this->challengeStore->create($user, $provider, $ipAddress);
    }

    /**
     * Tạo Sanctum Personal Access Token kèm khóa ký phiên HMAC 256-bit được mã hóa lưu trong DB.
     *
     * @return array{plain_text_token: string, signing_key: string}
     */
    public function createSignedToken(User $user, string $name = 'api-token'): array
    {
        $newAccessToken = $user->createToken($name);
        $signingKey = bin2hex(random_bytes(32));

        $newAccessToken->accessToken->forceFill([
            'signing_key_encrypted' => Crypt::encryptString($signingKey),
        ])->save();

        return [
            'plain_text_token' => $newAccessToken->plainTextToken,
            'signing_key' => $signingKey,
        ];
    }

    /**
     * Tạo cặp Access/Refresh Token kèm khóa ký phiên HMAC thông qua TokenService.
     *
     * @return array{token: string, access_token: string, refresh_token: string, signing_key: string, token_type: string, expires_in: int}
     */
    public function issueSignedTokenPair(User $user, Request $request, string $name = 'api-token'): array
    {
        $pair = app(\App\Services\Security\TokenService::class)->issueTokenPair(
            $user,
            $request->header('X-Device-Id'),
            $request->header('X-Device-Name'),
            $request->ip(),
            $name
        );
        unset($pair['refresh_model']);

        return $pair;
    }

    /**
     * Chuẩn hóa dữ liệu user trả về khi đăng nhập thành công.
     *
     * @return array<string, mixed>
     */
    public function formatAuthUser(User $user, Request $request, bool $includeRole = false): array
    {
        $data = (new UserResource($user))->resolve($request);

        $data['email'] = $user->email;
        $data['email_verified_at'] = $user->email_verified_at;
        $data['two_factor_enabled'] = $user->hasEnabledTwoFactorAuthentication();

        if ($includeRole) {
            $data['role'] = $user->role;
        }

        return $data;
    }
}
