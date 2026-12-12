<?php

namespace App\Http\Middleware;

use App\Services\Security\AnomalyDetectorService;
use App\Services\Security\RedisTokenBucketLimiter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TokenBucketThrottle
{
    private RedisTokenBucketLimiter $limiter;
    private AnomalyDetectorService $anomalyDetector;

    public function __construct(
        RedisTokenBucketLimiter $limiter,
        AnomalyDetectorService $anomalyDetector
    ) {
        $this->limiter = $limiter;
        $this->anomalyDetector = $anomalyDetector;
    }

    /**
     * Enforce dual Token Bucket rate limiting by BOTH IP and User ID.
     */
    public function handle(
        Request $request,
        Closure $next,
        string $action = 'general',
        int $userLimit = 60,
        int $ipLimit = 120
    ): Response {
        $ip = $request->ip() ?: '0.0.0.0';
        $user = $request->user();
        $userId = $user?->id;
        $deviceId = $request->header('X-Device-Id');

        // 1. Check IP bucket
        $ipResult = $this->limiter->consume("{$action}:ip:" . sha1($ip), $ipLimit, $ipLimit);
        if (!$ipResult['allowed']) {
            return $this->buildTooManyRequestsResponse($ipResult, $userId, $ip, $deviceId, $action);
        }

        $effectiveLimit = $ipResult['limit'];
        $effectiveRemaining = $ipResult['remaining'];

        // 2. Check User ID bucket if authenticated
        if ($userId !== null) {
            $userResult = $this->limiter->consume("{$action}:user:{$userId}", $userLimit, $userLimit);
            if (!$userResult['allowed']) {
                return $this->buildTooManyRequestsResponse($userResult, $userId, $ip, $deviceId, $action);
            }

            $effectiveLimit = $userResult['limit'];
            $effectiveRemaining = min($effectiveRemaining, $userResult['remaining']);

            if ($userResult['remaining'] <= 1) {
                $this->anomalyDetector->recordBurst($userId, $ip, $deviceId);
            }
        } elseif ($ipResult['remaining'] <= 1) {
            $this->anomalyDetector->recordBurst(null, $ip, $deviceId);
        }

        $response = $next($request);

        $response->headers->set('X-RateLimit-Limit', (string) $effectiveLimit);
        $response->headers->set('X-RateLimit-Remaining', (string) $effectiveRemaining);

        return $response;
    }

    private function buildTooManyRequestsResponse(
        array $result,
        ?int $userId,
        string $ip,
        ?string $deviceId,
        string $action
    ): Response {
        $this->anomalyDetector->recordRateLimitHit($userId, $ip, $deviceId, $action);
        $retryAfter = max(1, (int) ($result['retry_after'] ?? 1));

        return response()->json([
            'code' => 'RATE_LIMITED',
            'message' => 'Bạn thao tác quá nhanh. Vui lòng thử lại sau.',
            'retry_after' => $retryAfter,
        ], 429)->withHeaders([
            'Retry-After' => (string) $retryAfter,
            'X-RateLimit-Limit' => (string) ($result['limit'] ?? 0),
            'X-RateLimit-Remaining' => '0',
        ]);
    }
}
