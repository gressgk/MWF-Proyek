<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        // Signature Secret Key — digunakan KHUSUS untuk verifikasi signature webhook Midtrans.
        // Berbeda dengan Server Key API yang digunakan untuk Snap dan Get Status API.
        // Lihat: Midtrans Dashboard → Settings → Access Keys → Signature Secret Key
        'signature_secret_key' => env('MIDTRANS_SIGNATURE_SECRET_KEY'),
        'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
        'snap_url' => env('MIDTRANS_IS_PRODUCTION', false)
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js',
        'api_url' => env('MIDTRANS_IS_PRODUCTION', false)
            ? 'https://app.midtrans.com/snap/v1'
            : 'https://app.sandbox.midtrans.com/snap/v1',
        'status_api_url' => env('MIDTRANS_IS_PRODUCTION', false)
            ? 'https://api.midtrans.com/v2'
            : 'https://api.sandbox.midtrans.com/v2',
        'subscription_api_url' => env('MIDTRANS_IS_PRODUCTION', false)
            ? 'https://api.midtrans.com/v1/subscriptions'
            : 'https://api.sandbox.midtrans.com/v1/subscriptions',
        // Batas nominal sementara (menunggu ketentuan resmi dari PM / Pengaturan Admin WeCare)
        'min_amount' => (int) env('MIDTRANS_MIN_AMOUNT', 1000),
        'max_amount' => (int) env('MIDTRANS_MAX_AMOUNT', 100000000),
        'observability' => [
            'enabled' => filter_var(env('MIDTRANS_OBSERVABILITY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'channel' => env('MIDTRANS_OBSERVABILITY_LOG_CHANNEL', 'midtrans_observability'),
            'allowed_environments' => ['local', 'testing'],
        ],
    ],

    'rajaongkir' => [
        'enabled' => filter_var(env('RAJAONGKIR_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'api_key' => env('RAJAONGKIR_API_KEY'),
        'base_url' => env('RAJAONGKIR_BASE_URL', 'https://rajaongkir.komerce.id/api/v1'),
        'connect_timeout' => env('RAJAONGKIR_CONNECT_TIMEOUT', 3),
        'timeout' => env('RAJAONGKIR_TIMEOUT', 8),
        'cache' => [
            'store' => env('RAJAONGKIR_CACHE_STORE'),
            'location_ttl_seconds' => (int) env('RAJAONGKIR_LOCATION_CACHE_TTL', 86400),
            'empty_location_ttl_seconds' => (int) env('RAJAONGKIR_EMPTY_LOCATION_CACHE_TTL', 300),
            'selection_token_ttl_seconds' => (int) env('RAJAONGKIR_SELECTION_TOKEN_TTL', 900),
            'quote_token_ttl_seconds' => (int) env('RAJAONGKIR_QUOTE_TOKEN_TTL', 900),
        ],
        'throttle' => [
            'location_per_minute' => (int) env('RAJAONGKIR_THROTTLE_LOCATION_PER_MINUTE', 20),
            'quote_per_minute' => (int) env('RAJAONGKIR_THROTTLE_QUOTE_PER_MINUTE', 6),
        ],
        'budget' => [
            'store' => env('RAJAONGKIR_BUDGET_CACHE_STORE'),
            'max_attempts_per_24h' => env('RAJAONGKIR_BUDGET_MAX_ATTEMPTS_24H', 60),
            'window_seconds' => env('RAJAONGKIR_BUDGET_WINDOW_SECONDS', 86400),
            'lock_seconds' => env('RAJAONGKIR_BUDGET_LOCK_SECONDS', 5),
            'lock_wait_seconds' => env('RAJAONGKIR_BUDGET_LOCK_WAIT_SECONDS', 2),
            'tracking_ceiling' => env('RAJAONGKIR_TRACKING_BUDGET_CEILING', 30),
            'tracking_protected_capacity' => env('RAJAONGKIR_TRACKING_PROTECTED_CAPACITY', 30),
        ],
        'tracking' => [
            'enabled' => filter_var(env('RAJAONGKIR_TRACKING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'scheduler_enabled' => filter_var(env('RAJAONGKIR_TRACKING_SCHEDULER_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'interval_hours' => env('RAJAONGKIR_TRACKING_INTERVAL_HOURS', 6),
            'max_attempts_per_run' => env('RAJAONGKIR_TRACKING_MAX_ATTEMPTS_PER_RUN', 10),
            'max_candidates_per_run' => env('RAJAONGKIR_TRACKING_MAX_CANDIDATES_PER_RUN', 100),
            'max_run_seconds' => env('RAJAONGKIR_TRACKING_MAX_RUN_SECONDS', 120),
            'claim_timeout_seconds' => env('RAJAONGKIR_TRACKING_CLAIM_TIMEOUT_SECONDS', 120),
            'overlap_lock_seconds' => env('RAJAONGKIR_TRACKING_OVERLAP_LOCK_SECONDS', 300),
            'overlap_store' => env('RAJAONGKIR_TRACKING_OVERLAP_STORE'),
            'cooldown_hours' => env('RAJAONGKIR_TRACKING_COOLDOWN_HOURS', 6),
            'backoff_hours' => [6, 12, 24, 48],
            'max_failure_count' => 1000,
            'max_consecutive_provider_failures' => 3,
        ],
    ],

];
