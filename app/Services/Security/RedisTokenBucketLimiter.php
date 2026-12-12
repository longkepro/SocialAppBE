<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Throwable;

class RedisTokenBucketLimiter
{
    private bool $redisUnavailable = false;

    private const LUA_TOKEN_BUCKET = <<<'LUA'
local key = KEYS[1]
local capacity = tonumber(ARGV[1])
local refill_per_ms = tonumber(ARGV[2])
local now_ms = tonumber(ARGV[3])
local cost = tonumber(ARGV[4])
local ttl_ms = tonumber(ARGV[5])

local data = redis.call('HMGET', key, 'tokens', 'last_refill_ms')
local tokens = tonumber(data[1])
local last_refill_ms = tonumber(data[2])

if tokens == nil or last_refill_ms == nil then
    tokens = capacity
    last_refill_ms = now_ms
else
    local elapsed = math.max(0, now_ms - last_refill_ms)
    tokens = math.min(capacity, tokens + (elapsed * refill_per_ms))
    last_refill_ms = now_ms
end

local allowed = 0
local retry_after = 0

if tokens >= cost then
    tokens = tokens - cost
    allowed = 1
else
    local needed = cost - tokens
    if refill_per_ms > 0 then
        retry_after = math.ceil(needed / (refill_per_ms * 1000))
    else
        retry_after = 60
    end
end

redis.call('HSET', key, 'tokens', tostring(tokens), 'last_refill_ms', tostring(last_refill_ms))
redis.call('PEXPIRE', key, ttl_ms)

return {allowed, math.floor(tokens), retry_after}
LUA;

    /**
     * Consume tokens from a Token Bucket backed by atomic Redis Lua script.
     *
     * @return array{allowed: bool, remaining: int, retry_after: int, limit: int}
     */
    public function consume(string $key, int $capacity, int $refillPerMinute, int $cost = 1): array
    {
        $capacity = max(1, $capacity);
        $refillPerMinute = max(1, $refillPerMinute);
        $cost = max(1, $cost);

        $nowMs = (int) round(microtime(true) * 1000);
        $refillPerMs = $refillPerMinute / 60000.0;
        $ttlMs = max(60000, (int) ceil(($capacity / $refillPerMinute) * 60000 * 2));

        if (!$this->redisUnavailable && config('cache.default') !== 'array') {
            try {
                $redisKey = "tb:{$key}";
                $res = Redis::connection('default')->eval(
                    self::LUA_TOKEN_BUCKET,
                    1,
                    $redisKey,
                    $capacity,
                    $refillPerMs,
                    $nowMs,
                    $cost,
                    $ttlMs
                );

                if (is_array($res) && count($res) >= 3) {
                    return [
                        'allowed' => ((int) $res[0]) === 1,
                        'remaining' => max(0, (int) $res[1]),
                        'retry_after' => max(0, (int) $res[2]),
                        'limit' => $capacity,
                    ];
                }
            } catch (Throwable $e) {
                // Remember Redis is down for this worker to avoid repeated 2s TCP timeouts
                $this->redisUnavailable = true;
            }
        }

        return $this->consumeWithCacheFallback($key, $capacity, $refillPerMs, $nowMs, $cost, $ttlMs);
    }

    /**
     * Non-Redis fallback for environments without a running Redis server.
     *
     * @return array{allowed: bool, remaining: int, retry_after: int, limit: int}
     */
    private function consumeWithCacheFallback(
        string $key,
        int $capacity,
        float $refillPerMs,
        int $nowMs,
        int $cost,
        int $ttlMs
    ): array {
        $cacheKey = "tb_fallback:{$key}";
        $state = Cache::get($cacheKey);

        if (!is_array($state) || !isset($state['tokens'], $state['last_refill_ms'])) {
            $tokens = (float) $capacity;
            $lastRefillMs = $nowMs;
        } else {
            $elapsed = max(0, $nowMs - (int) $state['last_refill_ms']);
            $tokens = min((float) $capacity, (float) $state['tokens'] + ($elapsed * $refillPerMs));
            $lastRefillMs = $nowMs;
        }

        $allowed = false;
        $retryAfter = 0;

        if ($tokens >= $cost) {
            $tokens -= $cost;
            $allowed = true;
        } else {
            $needed = $cost - $tokens;
            $retryAfter = $refillPerMs > 0 ? (int) ceil($needed / ($refillPerMs * 1000)) : 60;
        }

        Cache::put(
            $cacheKey,
            ['tokens' => $tokens, 'last_refill_ms' => $lastRefillMs],
            now()->addMilliseconds($ttlMs)
        );

        return [
            'allowed' => $allowed,
            'remaining' => max(0, (int) floor($tokens)),
            'retry_after' => max(0, $retryAfter),
            'limit' => $capacity,
        ];
    }
}
