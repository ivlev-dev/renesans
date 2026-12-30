<?php

declare(strict_types=1);

use App\Health\DatabaseHealthCheck;
use App\Health\StorageHealthCheck;

return [
    'endpoints' => [
        'public' => true,
    ],
    'health' => [
        'checks' => [
            DatabaseHealthCheck::class,
            StorageHealthCheck::class,
        ],
    ],
];
