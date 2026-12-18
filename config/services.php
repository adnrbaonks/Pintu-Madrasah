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

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-1.5-flash'),
    ],

    'emis' => [
        'token_ttl' => (int) env('EMIS_TOKEN_TTL', 7200),
        'gtk_token_ttl' => (int) env('EMIS_GTK_TOKEN_TTL', 28800),
        'crypto_key' => env('EMIS_CRYPTO_KEY', 'a2c36eb2w1em50d6665dc5d61a68b400'),
        'crypto_iv' => env('EMIS_CRYPTO_IV', 'emisBase64IVkeys'),
    ],

    'google_drive' => [
        'service_account_json' => env('GOOGLE_SERVICE_ACCOUNT_JSON'),
        'client_id' => env('GDRIVE_CLIENT_ID'),
        'client_secret' => env('GDRIVE_CLIENT_SECRET'),
        'refresh_token' => env('GDRIVE_REFRESH_TOKEN'),
        'folder_id' => env('GOOGLE_DRIVE_FOLDER_ID', env('GDRIVE_FOLDER_ID')),
        'shared_drive_id' => env('GOOGLE_DRIVE_SHARED_DRIVE_ID'),
        'public_sharing' => (bool) env('GOOGLE_DRIVE_PUBLIC_SHARING', false),
        'http_connect_timeout' => (int) env('GOOGLE_DRIVE_HTTP_CONNECT_TIMEOUT', 15),
        'http_timeout' => (int) env('GOOGLE_DRIVE_HTTP_TIMEOUT', 120),
        'lock_ttl' => (int) env('GOOGLE_DRIVE_LOCK_TTL', 240),
        'lock_store' => env('GOOGLE_DRIVE_LOCK_STORE'),
        'retry_until_minutes' => (int) env('GOOGLE_DRIVE_RETRY_UNTIL_MINUTES', 30),
        'recovery_stale_minutes' => (int) env('GOOGLE_DRIVE_RECOVERY_STALE_MINUTES', 5),
        'recovery_batch_size' => (int) env('GOOGLE_DRIVE_RECOVERY_BATCH_SIZE', 50),
        'recovery_max_attempts' => (int) env('GOOGLE_DRIVE_RECOVERY_MAX_ATTEMPTS', 5),
        'recovery_cooldown_seconds' => (int) env('GOOGLE_DRIVE_RECOVERY_COOLDOWN_SECONDS', 300),
        'recovery_max_cooldown_seconds' => (int) env('GOOGLE_DRIVE_RECOVERY_MAX_COOLDOWN_SECONDS', 3600),
        'recovery_pending_reap_minutes' => (int) env('GOOGLE_DRIVE_RECOVERY_PENDING_REAP_MINUTES', 60),
        'recovery_uploading_stale_minutes' => (int) env('GOOGLE_DRIVE_RECOVERY_UPLOADING_STALE_MINUTES', 15),
        'reconcile_max_attempts' => (int) env('GOOGLE_DRIVE_RECONCILE_MAX_ATTEMPTS', 3),
        'reconcile_initial_delay_ms' => (int) env('GOOGLE_DRIVE_RECONCILE_INITIAL_DELAY_MS', 500),
        'reconcile_max_total_seconds' => (int) env('GOOGLE_DRIVE_RECONCILE_MAX_TOTAL_SECONDS', 15),
        'lookup_page_size' => (int) env('GOOGLE_DRIVE_LOOKUP_PAGE_SIZE', 100),
        'lookup_max_pages' => (int) env('GOOGLE_DRIVE_LOOKUP_MAX_PAGES', 20),
        'lookup_max_total_seconds' => (float) env('GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS', 60),
    ],

    'api_gateway' => [
        'legacy_env_key' => env('API_GATEWAY_KEY'),
    ],

    'webhooks' => [
        'queue' => env('WEBHOOK_QUEUE', 'webhooks'),
        'require_https' => env('WEBHOOK_REQUIRE_HTTPS', true),
        'allowed_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('WEBHOOK_ALLOWED_HOSTS', ''))
        ))),
        'connect_timeout_seconds' => (int) env('WEBHOOK_CONNECT_TIMEOUT', 5),
        'timeout_seconds' => (int) env('WEBHOOK_TIMEOUT', 15),
        'max_response_bytes' => (int) env('WEBHOOK_MAX_RESPONSE_BYTES', 2000),
    ],

];
