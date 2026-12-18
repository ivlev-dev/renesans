<?php

declare(strict_types=1);

$appName = $env?->get('APP_NAME', 'Renesans Skeleton') ?? 'Renesans Skeleton';
$appUrl = $env?->get('APP_URL', 'http://localhost:8080') ?? 'http://localhost:8080';

return [
    'name' => $appName,
    'url' => rtrim($appUrl, '/'),
    'env' => $env?->get('APP_ENV', 'development') ?? 'development',
    'debug' => $env?->bool('APP_DEBUG', true) ?? true,
];
