<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Feature Toggle
    |--------------------------------------------------------------------------
    |
    | Disabled by default until owner approves staging/production pilot rollout.
    |
    */
    'enabled' => (bool) env('ATTENDANCE_APP_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Retire Legacy Browser Self Check-In
    |--------------------------------------------------------------------------
    |
    | When both `enabled` and this flag are true, employees cannot self-punch
    | via POST /attendance/toggle and are guided to use QR Attendance instead.
    | HR manual entry and regularization remain unaffected.
    |
    */
    'retire_portal_self_checkin' => (bool) env('ATTENDANCE_APP_RETIRE_PORTAL_SELF_CHECKIN', true),

    /*
    |--------------------------------------------------------------------------
    | Routing & Subdomain
    |--------------------------------------------------------------------------
    |
    | Set ATTENDANCE_APP_SUBDOMAIN (e.g. "attendance.example.com") when pointing
    | a dedicated cPanel subdomain to the same Laravel public/ directory.
    | Leave null to serve only under /{path_prefix}.
    |
    */
    'subdomain' => env('ATTENDANCE_APP_SUBDOMAIN') ?: null,
    'path_prefix' => trim((string) env('ATTENDANCE_APP_PATH_PREFIX', 'attendance-app'), '/'),

    /*
    |--------------------------------------------------------------------------
    | QR & Session Timings (Server Clock Authoritative)
    |--------------------------------------------------------------------------
    */
    'qr_ttl_seconds' => max(5, min(3600, (int) env('ATTENDANCE_APP_QR_TTL_SECONDS', 20))),
    'poll_interval_ms' => max(1000, min(5000, (int) env('ATTENDANCE_APP_POLL_INTERVAL_MS', 1000))),
    'capture_grant_ttl_seconds' => max(15, min(300, (int) env('ATTENDANCE_APP_CAPTURE_GRANT_TTL_SECONDS', 60))),
    'session_idle_timeout_minutes' => max(1, min(1440, (int) env('ATTENDANCE_APP_SESSION_IDLE_TIMEOUT_MINUTES', 15))),
    'heartbeat_write_interval_seconds' => max(5, min(300, (int) env('ATTENDANCE_APP_HEARTBEAT_WRITE_INTERVAL_SECONDS', 30))),
    'min_checkout_cooldown_seconds' => max(0, min(43200, (int) env('ATTENDANCE_APP_MIN_CHECKOUT_COOLDOWN_SECONDS', 120))),

    /*
    |--------------------------------------------------------------------------
    | Opaque Token Format
    |--------------------------------------------------------------------------
    */
    'token_prefix' => 'hrms-att:v1:',
    'token_bytes' => 32,
    'native_token_ttl_days' => max(1, min(90, (int) env('ATTENDANCE_APP_NATIVE_TOKEN_TTL_DAYS', 14))),

    /*
    |--------------------------------------------------------------------------
    | Private Photo Capture & Retention
    |--------------------------------------------------------------------------
    */
    'photo' => [
        'capture_source' => (string) env('ATTENDANCE_APP_CAPTURE_SOURCE', 'station'),
        'disk' => (string) env('ATTENDANCE_APP_PHOTO_DISK', 'local'),
        'base_path' => 'attendance-captures',
        'max_upload_kb' => max(256, min(5120, (int) env('ATTENDANCE_APP_MAX_UPLOAD_KB', 2048))),
        'max_dimension_px' => max(512, min(4096, (int) env('ATTENDANCE_APP_MAX_DIMENSION_PX', 2048))),
        'target_max_edge_px' => max(320, min(1280, (int) env('ATTENDANCE_APP_TARGET_MAX_EDGE_PX', 720))),
        'jpeg_quality' => max(50, min(95, (int) env('ATTENDANCE_APP_JPEG_QUALITY', 82))),
        'retention_days' => max(1, min(3650, (int) env('ATTENDANCE_APP_PHOTO_RETENTION_DAYS', 30))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate Limits (Requests per Minute)
    |--------------------------------------------------------------------------
    */
    'rate_limits' => [
        'login' => (int) env('ATTENDANCE_APP_RATE_LOGIN', 10),
        'scan' => (int) env('ATTENDANCE_APP_RATE_SCAN', 30),
        'submit' => (int) env('ATTENDANCE_APP_RATE_SUBMIT', 20),
        'poll' => (int) env('ATTENDANCE_APP_RATE_POLL', 120),
        'admin' => (int) env('ATTENDANCE_APP_RATE_ADMIN', 60),
    ],
];
