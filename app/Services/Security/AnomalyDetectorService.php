<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Cache;
use Throwable;

class AnomalyDetectorService
{
    private const STRIKE_WINDOW_MINUTES = 5;
    private const CAPTCHA_FLAG_TTL_MINUTES = 15;
    private const CAPTCHA_STRIKE_THRESHOLD = 2;
    private const AUTO_BAN_STRIKE_THRESHOLD = 10;
    private const AUTO_BAN_DURATION_HOURS = 24;

    private DeviceBanService $deviceBanService;

    public function __construct(DeviceBanService $deviceBanService)
    {
        $this->deviceBanService = $deviceBanService;
    }

    /**
     * Record a 429 rate-limit violation. Escalates to CAPTCHA requirement and auto-ban.
     */
    public function recordRateLimitHit(?int $userId, string $ip, ?string $deviceId, string $action): void
    {
        $actorKey = $this->actorKey($userId, $ip, $deviceId);
        $strikes = $this->incrementCounter("anomaly_strikes:{$actorKey}", self::STRIKE_WINDOW_MINUTES);

        if ($strikes >= self::CAPTCHA_STRIKE_THRESHOLD) {
            $this->requireCaptcha($userId, $ip, $deviceId);
        }

        if ($strikes >= self::AUTO_BAN_STRIKE_THRESHOLD && $deviceId !== null && trim($deviceId) !== '') {
            $this->deviceBanService->banDevice(
                trim($deviceId),
                "Tự động khóa thiết bị do gửi request spam vượt ngưỡng ({$action}).",
                'auto_spam',
                null,
                self::AUTO_BAN_DURATION_HOURS
            );
        }
    }

    /**
     * Record a rapid burst (bucket remaining <= 1) to proactively require invisible CAPTCHA.
     */
    public function recordBurst(?int $userId, string $ip, ?string $deviceId): void
    {
        $actorKey = $this->actorKey($userId, $ip, $deviceId);
        $bursts = $this->incrementCounter("anomaly_burst:{$actorKey}", 1);

        if ($bursts >= 3) {
            $this->requireCaptcha($userId, $ip, $deviceId);
        }
    }

    /**
     * Record a failed CAPTCHA verification attempt.
     */
    public function recordFailedCaptcha(?int $userId, string $ip, ?string $deviceId): void
    {
        $actorKey = $this->actorKey($userId, $ip, $deviceId);
        $failures = $this->incrementCounter("captcha_fail:{$actorKey}", 10);

        if ($failures >= 5 && $deviceId !== null && trim($deviceId) !== '') {
            $this->deviceBanService->banDevice(
                trim($deviceId),
                'Tự động khóa thiết bị do giải sai CAPTCHA liên tiếp.',
                'auto_spam',
                null,
                self::AUTO_BAN_DURATION_HOURS
            );
        }
    }

    public function requireCaptcha(?int $userId, string $ip, ?string $deviceId): void
    {
        try {
            $actorKey = $this->actorKey($userId, $ip, $deviceId);
            Cache::put("captcha_required:{$actorKey}", true, now()->addMinutes(self::CAPTCHA_FLAG_TTL_MINUTES));
        } catch (Throwable $e) {
            // Ignore cache errors
        }
    }

    public function isCaptchaRequired(?int $userId, string $ip, ?string $deviceId): bool
    {
        try {
            $actorKey = $this->actorKey($userId, $ip, $deviceId);

            return (bool) Cache::get("captcha_required:{$actorKey}", false);
        } catch (Throwable $e) {
            return false;
        }
    }

    public function clearCaptchaRequirement(?int $userId, string $ip, ?string $deviceId): void
    {
        try {
            $actorKey = $this->actorKey($userId, $ip, $deviceId);
            Cache::forget("captcha_required:{$actorKey}");
            Cache::forget("anomaly_burst:{$actorKey}");
        } catch (Throwable $e) {
            // Ignore cache errors
        }
    }

    private function incrementCounter(string $key, int $ttlMinutes): int
    {
        try {
            $current = (int) Cache::get($key, 0);
            $next = $current + 1;
            Cache::put($key, $next, now()->addMinutes($ttlMinutes));

            return $next;
        } catch (Throwable $e) {
            return 0;
        }
    }

    private function actorKey(?int $userId, string $ip, ?string $deviceId): string
    {
        if ($deviceId !== null && trim($deviceId) !== '') {
            return 'dev:' . sha1(trim($deviceId));
        }
        if ($userId !== null) {
            return 'usr:' . $userId;
        }

        return 'ip:' . sha1($ip);
    }
}
