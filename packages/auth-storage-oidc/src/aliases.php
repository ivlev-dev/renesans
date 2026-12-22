<?php

declare(strict_types=1);

/**
 * BC-алиасы публичных классов renesans/auth-storage-oidc в старом namespace Renesans\AuthStorage.
 * Классы перенесены в отдельный пакет, чтобы renesans/auth-storage не требовал доменные пакеты.
 */

use Renesans\AuthStorage\Oidc\DatabaseOidcAuthorizationStateStore;
use Renesans\AuthStorage\Oidc\DatabaseDiscoveryCache;
use Renesans\AuthStorage\Oidc\DatabaseJwksCache;

$aliases = [
    DatabaseOidcAuthorizationStateStore::class => 'Renesans\AuthStorage\\DatabaseOidcAuthorizationStateStore',
    DatabaseDiscoveryCache::class => 'Renesans\AuthStorage\\DatabaseDiscoveryCache',
    DatabaseJwksCache::class => 'Renesans\AuthStorage\\DatabaseJwksCache',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
