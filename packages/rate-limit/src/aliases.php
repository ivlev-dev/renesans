<?php

declare(strict_types=1);

/**
 * BC-алиас ClientIpRateLimitKeyResolver в старом namespace Renesans\Security.
 * Класс перенесён в renesans/rate-limit, чтобы renesans/security не зависел от rate-limit.
 */

$aliases = [
    'Renesans\\RateLimit\\ClientIpRateLimitKeyResolver' => 'Renesans\\Security\\ClientIpRateLimitKeyResolver',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
