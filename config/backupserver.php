<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Admin IP Whitelisting (SEC-2.1)
    |--------------------------------------------------------------------------
    | Comma-separated CIDR ranges allowed to access /admin/* and /horizon/*.
    | Leave empty or '*' only in local development; set explicit CIDRs in prod.
    */
    'admin_allowed_cidrs' => array_filter(array_map(
        'trim',
        explode(',', env('ADMIN_ALLOWED_CIDRS', ''))
    )),

    /*
    |--------------------------------------------------------------------------
    | Account Size Threshold (FR-2)
    |--------------------------------------------------------------------------
    | Hard threshold in MB (20480 = 20 GB). Accounts strictly exceeding this
    | threshold are automatically flagged and excluded unless overridden.
    */
    'default_max_account_size_mb' => (int) env('BACKUP_MAX_ACCOUNT_SIZE_MB', 20480),

    /*
    |--------------------------------------------------------------------------
    | Retention Policy (FR-4.3)
    |--------------------------------------------------------------------------
    | Strict 7-day rolling retention window with zero-data-loss safety floor.
    */
    'default_retention_days' => (int) env('BACKUP_RETENTION_DAYS', 7),
    'minimum_verified_snapshots' => (int) env('BACKUP_MIN_VERIFIED_SNAPSHOTS', 1),

    /*
    |--------------------------------------------------------------------------
    | Zero-Trust SSO Configuration (SEC-4)
    |--------------------------------------------------------------------------
    */
    'sso' => [
        'jwt_secret' => env('SSO_JWT_SECRET', env('APP_KEY')),
        'jwt_algo' => env('SSO_JWT_ALGO', 'HS256'),
        'jwt_public_key_path' => env('SSO_JWT_PUBLIC_KEY_PATH'),
        'jwt_private_key_path' => env('SSO_JWT_PRIVATE_KEY_PATH'),
        'token_ttl_seconds' => (int) env('SSO_TOKEN_TTL_SECONDS', 60),
        'session_ttl_minutes' => (int) env('SSO_SESSION_TTL_MINUTES', 30),
        'hmac_secret' => env('SSO_HMAC_SECRET', env('APP_KEY')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Non-Root Runner & Load Throttling (FR-3.2, SEC-3)
    |--------------------------------------------------------------------------
    */
    'runner_user' => env('BACKUP_RUNNER_USER', 'backup-runner'),
    'default_max_load_threshold' => (float) env('BACKUP_MAX_LOAD_THRESHOLD', 4.0),
    'default_max_concurrent_per_server' => (int) env('BACKUP_MAX_CONCURRENT_PER_SERVER', 2),
    'load_backoff_seconds' => (int) env('BACKUP_LOAD_BACKOFF_SECONDS', 180),

    // Disk read cap and CPU quota for a running backup on the WHM server (systemd units).
    // Backups also run at Nice 19 / idle I/O, so client sites always come first.
    'backup_io_read_limit' => env('BACKUP_IO_READ_LIMIT', '60M'),
    'backup_cpu_quota' => env('BACKUP_CPU_QUOTA', '400'), // percent of one core

    // Daily backup start time and the timezone it is in.
    'backup_time' => env('BACKUP_TIME', '02:00'),
    'schedule_timezone' => env('BACKUP_TIMEZONE', 'Asia/Kolkata'),
    'restore_staging_root' => env('BACKUP_RESTORE_STAGING_ROOT', '/tmp'),

    /*
    |--------------------------------------------------------------------------
    | Alerting
    |--------------------------------------------------------------------------
    */
    'alert_webhook_url' => env('BACKUP_ALERT_WEBHOOK_URL'),
    'alert_email' => env('BACKUP_ALERT_EMAIL'),
];
