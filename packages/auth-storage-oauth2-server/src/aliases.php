<?php

declare(strict_types=1);

/**
 * BC-алиасы публичных классов renesans/auth-storage-oauth2-server в старом namespace Renesans\AuthStorage.
 * Классы перенесены в отдельный пакет, чтобы renesans/auth-storage не требовал доменные пакеты.
 */

use Renesans\AuthStorage\OAuth2\Server\DatabaseClientStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseAuthorizationCodeStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseAccessTokenStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseRefreshTokenStore;

$aliases = [
    DatabaseClientStore::class => 'Renesans\AuthStorage\\DatabaseClientStore',
    DatabaseAuthorizationCodeStore::class => 'Renesans\AuthStorage\\DatabaseAuthorizationCodeStore',
    DatabaseAccessTokenStore::class => 'Renesans\AuthStorage\\DatabaseAccessTokenStore',
    DatabaseRefreshTokenStore::class => 'Renesans\AuthStorage\\DatabaseRefreshTokenStore',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
