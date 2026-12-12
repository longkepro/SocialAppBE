<?php

return [
    'enforcement' => env('HMAC_ENFORCEMENT', 'enforce'), // enforce | optional | off
    'version' => 'v1',
    'app_secret' => env('HMAC_APP_SECRET', ''),
    'timestamp_leeway_seconds' => (int) env('HMAC_TIMESTAMP_LEEWAY_SECONDS', 300),
    'nonce_ttl_seconds' => (int) env('HMAC_NONCE_TTL_SECONDS', 360),
    'strict_session_key_on_bearer' => true,
];
