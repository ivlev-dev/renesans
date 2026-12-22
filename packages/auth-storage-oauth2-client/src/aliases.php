<?php

declare(strict_types=1);

/**
 * BC-алиасы публичных классов renesans/auth-storage-oauth2-client в старом namespace Renesans\AuthStorage.
 * Классы перенесены в отдельный пакет, чтобы renesans/auth-storage не требовал доменные пакеты.
 */

use Renesans\AuthStorage\OAuth2\Client\DatabaseAuthorizationStateStore;
use Renesans\AuthStorage\OAuth2\Client\DatabaseTokenStore;

$aliases = [
    DatabaseAuthorizationStateStore::class => 'Renesans\AuthStorage\\DatabaseAuthorizationStateStore',
    DatabaseTokenStore::class => 'Renesans\AuthStorage\\DatabaseTokenStore',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
