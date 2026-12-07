<?php

namespace App\Services\Auth;

use App\Http\Resources\UserResource;
use App\Models\TwoFactorChallenge;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AuthSessionService
{
    public const CHALLENGE_TTL_SECONDS = 300;
    public const MAX_CHALLENGE_ATTEMPTS = 5;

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
     * Thu hồi token Sanctum và các phiên thử thách 2FA chưa tiêu thụ của user.
     */
    public function revokeAllSessions(User $user, ?int $exceptTokenId = null): void
    {
        if ($exceptTokenId !== null) {
            $user->tokens()->where('id', '!=', $exceptTokenId)->delete();
        } else {
            $user->tokens()->delete();
        }

        if (Schema::hasTable('two_factor_challenges')) {
            TwoFactorChallenge::where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->delete();
        }
    }

    /**
     * Tạo phiên thử thách 2FA ngắn hạn (5 phút, lưu SHA-256 hash trong DB).
     *
     * @return array{challenge_token: string, expires_in: int}
     */
    public function createTwoFactorChallenge(User $user, string $provider = 'password', ?string $ipAddress = null): array
    {
        TwoFactorChallenge::where('user_id', $user->id)
            ->where('expires_at', '<', now())
            ->delete();

        $plainToken = bin2hex(random_bytes(32));

        TwoFactorChallenge::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainToken),
            'provider' => $provider,
            'attempts' => 0,
            'expires_at' => now()->addSeconds(self::CHALLENGE_TTL_SECONDS),
            'ip_address' => $ipAddress,
        ]);

        return [
            'challenge_token' => $plainToken,
            'expires_in' => self::CHALLENGE_TTL_SECONDS,
        ];
    }

    /**
     * Chuẩn hóa dữ liệu user trả về khi đăng nhập thành công.
     *
     * @return array<string, mixed>
     */
    public function formatAuthUser(User $user, Request $request, bool $includeRole = false): array
    {
        $data = (new UserResource($user))->toArray($request);

        $data['email'] = $user->email;
        $data['email_verified_at'] = $user->email_verified_at;
        $data['two_factor_enabled'] = $user->hasEnabledTwoFactorAuthentication();

        if ($includeRole) {
            $data['role'] = $user->role;
        }

        return $data;
    }
}
