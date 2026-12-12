<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class TwoFactorChallengeStore
{
    public function storeName(): string
    {
        return (string) (config('two_factor.challenge_store') ?: config('cache.default', 'file'));
    }

    public function repository(): Repository
    {
        return Cache::store($this->storeName());
    }

    public function ttlSeconds(): int
    {
        return max(30, (int) config('two_factor.challenge_ttl_seconds', 300));
    }

    public function maxAttempts(): int
    {
        return max(1, (int) config('two_factor.max_attempts', 5));
    }

    public function lockSeconds(): int
    {
        return max(1, (int) config('two_factor.lock_seconds', 10));
    }

    public function lockWaitSeconds(): int
    {
        return max(1, (int) config('two_factor.lock_wait_seconds', 5));
    }

    public function hashToken(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    public function challengeKey(string $tokenHash): string
    {
        return $this->keyPrefix() . ':challenge:' . $tokenHash;
    }

    public function challengeLockKey(string $tokenHash): string
    {
        return $this->keyPrefix() . ':challenge:lock:' . $tokenHash;
    }

    public function userEpochKey(int $userId): string
    {
        return $this->keyPrefix() . ':user_epoch:' . $userId;
    }

    public function userEpochLockKey(int $userId): string
    {
        return $this->keyPrefix() . ':user_epoch:lock:' . $userId;
    }

    /**
     * Khởi tạo phiên thử thách 2FA ngắn hạn trong Redis/Cache (chỉ lưu SHA-256 của challenge_token).
     *
     * @return array{challenge_token: string, expires_in: int}
     */
    public function create(User $user, string $provider = 'password', ?string $ipAddress = null): array
    {
        $repo = $this->repository();
        $ttl = $this->ttlSeconds();
        $plainToken = bin2hex(random_bytes(32));
        $tokenHash = $this->hashToken($plainToken);

        $this->withLock(
            $repo,
            $this->userEpochLockKey($user->id),
            function () use ($repo, $user, $provider, $ipAddress, $ttl, $tokenHash): void {
                $epochKey = $this->userEpochKey($user->id);
                $epoch = (int) $repo->get($epochKey, 0);

                // Gia hạn epoch key vượt quá TTL của challenge mới nhất để tránh epoch hết hạn sớm hơn challenge cũ.
                if ($epoch > 0) {
                    $repo->put($epochKey, $epoch, $ttl + 60);
                }

                $now = Carbon::now()->timestamp;
                $expiresAt = $now + $ttl;

                $repo->put(
                    $this->challengeKey($tokenHash),
                    [
                        'user_id' => $user->id,
                        'provider' => $provider,
                        'attempts' => 0,
                        'ip_address' => $ipAddress,
                        'user_epoch' => $epoch,
                        'issued_at' => $now,
                        'expires_at' => $expiresAt,
                    ],
                    $ttl
                );
            }
        );

        return [
            'challenge_token' => $plainToken,
            'expires_in' => $ttl,
        ];
    }

    /**
     * Đọc thông tin challenge hiện còn hiệu lực (chủ yếu dùng cho kiểm tra/audit read-only).
     *
     * @return array<string, mixed>|null
     */
    public function findActive(string $plainToken): ?array
    {
        $repo = $this->repository();
        $tokenHash = $this->hashToken($plainToken);
        $payload = $repo->get($this->challengeKey($tokenHash));

        if (! $this->isPayloadActive($repo, $payload)) {
            return null;
        }

        return $payload;
    }

    /**
     * Khóa phân tán theo token_hash để bảo đảm kiểm tra, đếm số lần thử sai và tiêu thụ challenge là nguyên tử.
     *
     * @param  callable(string, array<string, mixed>|null): mixed  $callback
     */
    public function withLockedChallenge(string $plainToken, callable $callback): mixed
    {
        $repo = $this->repository();
        $tokenHash = $this->hashToken($plainToken);

        return $this->withLock(
            $repo,
            $this->challengeLockKey($tokenHash),
            function () use ($repo, $tokenHash, $callback) {
                $payload = $repo->get($this->challengeKey($tokenHash));

                if (! $this->isPayloadActive($repo, $payload)) {
                    if ($payload !== null) {
                        $this->consume($tokenHash);
                    }

                    return $callback($tokenHash, null);
                }

                return $callback($tokenHash, $payload);
            }
        );
    }

    /**
     * Ghi nhận 1 lần nhập sai mã và giữ nguyên mốc expires_at ban đầu (không gia hạn TTL).
     * Nếu chạm ngưỡng tối đa thì xóa ngay challenge và trả về locked = true.
     *
     * @param  array<string, mixed>  $challenge
     * @return array{attempts: int, locked: bool}
     */
    public function recordFailedAttempt(string $tokenHash, array $challenge): array
    {
        $attempts = ((int) ($challenge['attempts'] ?? 0)) + 1;

        if ($attempts >= $this->maxAttempts()) {
            $this->consume($tokenHash);

            return [
                'attempts' => $attempts,
                'locked' => true,
            ];
        }

        $remainingTtl = max(1, ((int) ($challenge['expires_at'] ?? 0)) - Carbon::now()->timestamp);
        $challenge['attempts'] = $attempts;

        $this->repository()->put(
            $this->challengeKey($tokenHash),
            $challenge,
            $remainingTtl
        );

        return [
            'attempts' => $attempts,
            'locked' => false,
        ];
    }

    /**
     * Xóa ngay challenge khỏi Redis/Cache sau khi dùng một lần, hết hạn hoặc bị thu hồi.
     */
    public function consume(string $tokenHash): void
    {
        $this->repository()->forget($this->challengeKey($tokenHash));
    }

    /**
     * Vô hiệu hóa toàn bộ challenge hiện có của user trong O(1) bằng cách tăng user_epoch.
     */
    public function revokeForUser(int $userId): void
    {
        $repo = $this->repository();
        $ttl = $this->ttlSeconds() + 60;

        $this->withLock(
            $repo,
            $this->userEpochLockKey($userId),
            function () use ($repo, $userId, $ttl): void {
                $epochKey = $this->userEpochKey($userId);
                $nextEpoch = ((int) $repo->get($epochKey, 0)) + 1;

                $repo->put($epochKey, $nextEpoch, $ttl);
            }
        );
    }

    private function keyPrefix(): string
    {
        $prefix = trim((string) config('two_factor.key_prefix', '2fa'), ':');

        return $prefix !== '' ? $prefix : '2fa';
    }

    private function isPayloadActive(Repository $repo, mixed $payload): bool
    {
        if (! is_array($payload)) {
            return false;
        }

        $userId = (int) ($payload['user_id'] ?? 0);
        $expiresAt = (int) ($payload['expires_at'] ?? 0);

        if ($userId <= 0 || $expiresAt <= Carbon::now()->timestamp) {
            return false;
        }

        $currentEpoch = (int) $repo->get($this->userEpochKey($userId), 0);
        $challengeEpoch = (int) ($payload['user_epoch'] ?? 0);

        return $currentEpoch <= $challengeEpoch;
    }

    private function withLock(Repository $repo, string $lockKey, callable $callback): mixed
    {
        if ($repo instanceof CacheRepository && $repo->getStore() instanceof LockProvider) {
            return $repo->lock($lockKey, $this->lockSeconds())
                ->block($this->lockWaitSeconds(), $callback);
        }

        return $callback();
    }
}
