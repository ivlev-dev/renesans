<?php

declare(strict_types=1);

$appName = $env?->get('APP_NAME', 'Renesans Skeleton') ?? 'Renesans Skeleton';
$appEnv = strtolower($env?->get('APP_ENV', 'production') ?? 'production');
$defaultMailer = $appEnv === 'production' ? 'smtp' : 'memory';

return [
    'mailer' => strtolower($env?->get('MAIL_MAILER', $defaultMailer) ?? $defaultMailer),
    'from' => [
        'address' => $env?->get('MAIL_FROM_ADDRESS', 'no-reply@example.com') ?? 'no-reply@example.com',
        'name' => $env?->get('MAIL_FROM_NAME', $appName) ?? $appName,
    ],
    'log' => [
        'level' => $env?->get('MAIL_LOG_LEVEL', 'info') ?? 'info',
        'max_body_bytes' => $env?->int('MAIL_LOG_MAX_BODY_BYTES', 0) ?: null,
    ],
    'smtp' => [
        'host' => $env?->get('MAIL_HOST', '127.0.0.1') ?? '127.0.0.1',
        'port' => $env?->int('MAIL_PORT', 2525) ?? 2525,
        'username' => $env?->get('MAIL_USERNAME'),
        'password' => $env?->get('MAIL_PASSWORD'),
        'encryption' => strtolower($env?->get('MAIL_ENCRYPTION', 'none') ?? 'none'),
        'timeout' => $env?->float('MAIL_TIMEOUT', 10.0) ?? 10.0,
        'helo_domain' => $env?->get('MAIL_HELO_DOMAIN'),
    ],
];
