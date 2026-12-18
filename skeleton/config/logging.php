<?php

declare(strict_types=1);

$level = $env?->get('LOG_LEVEL', 'debug') ?? 'debug';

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
