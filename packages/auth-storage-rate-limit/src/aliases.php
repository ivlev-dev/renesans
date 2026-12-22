<?php

declare(strict_types=1);

/**
 * BC-алиасы публичных классов renesans/auth-storage-rate-limit в старом namespace Renesans\AuthStorage.
 * Классы перенесены в отдельный пакет, чтобы renesans/auth-storage не требовал доменные пакеты.
 */

use Renesans\AuthStorage\RateLimit\DatabaseRateLimitStore;

$aliases = [
    DatabaseRateLimitStore::class => 'Renesans\AuthStorage\\DatabaseRateLimitStore',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
