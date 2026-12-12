<?php

return [
    'challenge_store' => env('TWO_FACTOR_CHALLENGE_STORE', env('CACHE_DRIVER', 'redis')),
    'challenge_ttl_seconds' => (int) env('TWO_FACTOR_CHALLENGE_TTL_SECONDS', 300),
    'max_attempts' => (int) env('TWO_FACTOR_MAX_ATTEMPTS', 5),
    'lock_seconds' => (int) env('TWO_FACTOR_LOCK_SECONDS', 10),
    'lock_wait_seconds' => (int) env('TWO_FACTOR_LOCK_WAIT_SECONDS', 5),
    'key_prefix' => env('TWO_FACTOR_KEY_PREFIX', '2fa'),
];
