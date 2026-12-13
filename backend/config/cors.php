<?php

/*
 | The API uses bearer tokens, not cookies, so credentials are never allowed cross-origin.
 | CORS_ALLOWED_ORIGINS is a comma-separated list of the web origins (admin app, marketplace site) that may call the API from a browser.
 | Empty = no browser origin is allowed (mobile apps and server-to-server calls are not affected by CORS).
 */
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Authorization', 'Content-Type', 'Accept', 'X-Organization', 'Idempotency-Key', 'X-Request-Id'],
    'exposed_headers' => ['X-Request-Id'],
    'max_age' => 600,
    'supports_credentials' => false,
];
