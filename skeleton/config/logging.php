<?php

declare(strict_types=1);

$appEnv = $env?->get('APP_ENV', 'production') ?? 'production';
$defaultLevel = $appEnv === 'production' ? 'info' : 'debug';
$level = $env?->get('LOG_LEVEL', $defaultLevel) ?? $defaultLevel;

return [
    'channel' => $env?->get('LOG_CHANNEL', 'app') ?? 'app',
    'level' => $level,
    'handlers' => [
        [
            'stream' => $env?->get('LOG_STREAM', 'stderr') ?? 'stderr',
            'level' => $level,
        ],
    ],
];
