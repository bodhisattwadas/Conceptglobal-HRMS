<?php

$nativeOrigins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('ATTENDANCE_APP_NATIVE_ORIGINS', 'capacitor://localhost,https://localhost,http://localhost'))
)));

return [
    'paths' => ['api/attendance-app/v1/native/*'],
    'allowed_methods' => ['GET', 'POST', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => $nativeOrigins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Request-Id', 'X-Requested-With'],
    'exposed_headers' => ['Retry-After'],
    'max_age' => 600,
    'supports_credentials' => false,
];
