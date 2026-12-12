<?php

namespace App\Http\Middleware;

use App\Services\Security\DeviceBanService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckBannedDevice
{
    private DeviceBanService $deviceBanService;

    public function __construct(DeviceBanService $deviceBanService)
    {
        $this->deviceBanService = $deviceBanService;
    }

    /**
     * Block requests coming from a banned device_id.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $deviceId = $request->header('X-Device-Id');

        if ($deviceId !== null && trim($deviceId) !== '') {
            $ban = $this->deviceBanService->getActiveBan(trim($deviceId));

            if ($ban !== null) {
                return response()->json([
                    'code' => 'DEVICE_BANNED',
                    'message' => 'Thiết bị này đã bị khóa do hành vi spam hoặc vi phạm quy định.',
                    'reason' => $ban['reason'] ?? null,
                    'banned_until' => $ban['banned_until'] ?? null,
                ], 403);
            }
        }

        return $next($request);
    }
}
