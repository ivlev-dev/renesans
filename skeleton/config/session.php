<?php

declare(strict_types=1);

$appEnv = $env?->get('APP_ENV', 'development') ?? 'development';
$secureDefault = $appEnv === 'production';
$secureRaw = $env?->get('SESSION_SECURE');
$secure = $secureRaw === null || trim($secureRaw) === ''
    ? $secureDefault
    : ($env?->bool('SESSION_SECURE', $secureDefault) ?? $secureDefault);

$directory = $env?->get('SESSION_PATH');
$directory = $directory !== null && trim($directory) !== ''
    ? trim($directory)
    : dirname(__DIR__) . '/storage/sessions';

return [
    'driver' => 'file',
    'directory' => $directory,
    'cookie_name' => $env?->get('SESSION_COOKIE', 'renesans_session') ?? 'renesans_session',
    'cookie_lifetime' => $env?->int('SESSION_COOKIE_LIFETIME', 0) ?? 0,
    'idle_timeout' => $env?->int('SESSION_IDLE_TIMEOUT', 1800) ?? 1800,
    'absolute_timeout' => $env?->int('SESSION_ABSOLUTE_TIMEOUT', 86400) ?? 86400,
    'secure' => $secure,
    'http_only' => true,
    'same_site' => $env?->get('SESSION_SAME_SITE', 'lax') ?? 'lax',
    'cookie_path' => '/',
    'domain' => null,
    'gc_probability' => $env?->int('SESSION_GC_PROBABILITY', 2) ?? 2,
    'id_bytes' => $env?->int('SESSION_ID_BYTES', 32) ?? 32,
];
