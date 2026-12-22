<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration — Dreama REST v1
    |--------------------------------------------------------------------------
    | Explicitly scopes CORS to /v1/* and /up with explicit allowed origins
    | (never '*' with credentials).
    */
    'paths' => ['v1/*', 'up'],

    'allowed_methods' => ['GET', 'POST', 'PATCH', 'PUT', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'CORS_ALLOWED_ORIGINS',
            'http://localhost:5173,http://127.0.0.1:5173,http://localhost:4173,http://127.0.0.1:4173',
        )),
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With'],

    'exposed_headers' => ['X-Dreama-Export-Code', 'Content-Disposition'],

    'max_age' => 600,

    'supports_credentials' => false,
];
