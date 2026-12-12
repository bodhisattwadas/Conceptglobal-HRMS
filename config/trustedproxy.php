<?php

$raw = env('TRUSTED_PROXIES', '');
$proxies = null;

if (is_string($raw)) {
    $trimmed = trim($raw);

    if ($trimmed === '*') {
        $proxies = '*';
    } elseif ($trimmed !== '') {
        $proxies = array_values(array_filter(array_map('trim', explode(',', $trimmed))));
    }
}

return [
    'proxies' => $proxies,
];
