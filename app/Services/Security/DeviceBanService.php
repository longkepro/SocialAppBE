<?php

namespace App\Services\Security;

use App\Models\BannedDevice;
use App\Models\RefreshToken;
use App\Models\UserDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeviceBanService
{
    public function recordUserDevice(
        int $userId,
        ?string $deviceId,
        ?string $deviceName = null,
        ?string $ip = null
    ): void {
        if ($deviceId === null || trim($deviceId) === '') {
            return;
        }

        $attributes = [
            'last_ip' => $ip,
            'last_active_at' => now(),
        ];

        if ($deviceName !== null && $deviceName !== '') {
            $attributes['device_name'] = $deviceName;
        }

        UserDevice::updateOrCreate(
            ['user_id' => $userId, 'device_id' => $deviceId],
            $attributes
        );
    }

    public function getActiveBan(?string $deviceId): ?array
    {
        if ($deviceId === null || trim($deviceId) === '') {
            return null;
        }

        $cacheKey = $this->cacheKey($deviceId);

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                if (($cached['banned'] ?? false) === true) {
                    if (empty($cached['banned_until']) || now()->lt($cached['banned_until'])) {
                        return $cached;
                    }
                } else {
                    return null;
                }
            }
        } catch (Throwable $e) {
            // Fall through to DB query if cache is unavailable
        }

        $ban = BannedDevice::where('device_id', $deviceId)->first();

        if ($ban && $ban->isActive()) {
            $payload = [
                'banned' => true,
                'reason' => $ban->reason,
                'banned_until' => $ban->banned_until?->toIso8601String(),
            ];

            try {
                Cache::put($cacheKey, $payload, now()->addMinutes(5));
            } catch (Throwable $e) {
                // Ignore cache write errors
            }

            return $payload;
        }

        try {
            Cache::put($cacheKey, ['banned' => false], now()->addMinutes(5));
        } catch (Throwable $e) {
            // Ignore cache write errors
        }

        return null;
    }

    public function banDevice(
        string $deviceId,
        ?string $reason = null,
        string $source = 'admin_manual',
        ?int $bannedBy = null,
        ?int $durationHours = null
    ): BannedDevice {
        $bannedUntil = $durationHours !== null ? now()->addHours($durationHours) : null;

        $ban = BannedDevice::updateOrCreate(
            ['device_id' => $deviceId],
            [
                'reason' => $reason,
                'source' => $source,
                'banned_by' => $bannedBy,
                'banned_until' => $bannedUntil,
            ]
        );

        $payload = [
            'banned' => true,
            'reason' => $ban->reason,
            'banned_until' => $ban->banned_until?->toIso8601String(),
        ];

        try {
            Cache::put($this->cacheKey($deviceId), $payload, now()->addMinutes(5));
        } catch (Throwable $e) {
            // Ignore cache write errors
        }

        $accessTokenIds = RefreshToken::where('device_id', $deviceId)
            ->whereNotNull('access_token_id')
            ->pluck('access_token_id')
            ->unique()
            ->values()
            ->all();

        RefreshToken::where('device_id', $deviceId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        if (!empty($accessTokenIds)) {
            DB::table('personal_access_tokens')
                ->whereIn('id', $accessTokenIds)
                ->delete();
        }

        return $ban;
    }

    public function unbanDevice(string $deviceId): bool
    {
        $deleted = BannedDevice::where('device_id', $deviceId)->delete() > 0;

        try {
            Cache::forget($this->cacheKey($deviceId));
        } catch (Throwable $e) {
            // Ignore cache errors
        }

        return $deleted;
    }

    private function cacheKey(string $deviceId): string
    {
        return "banned_device:{$deviceId}";
    }
}
