<?php

declare(strict_types=1);

/**
 * BC-алиасы публичных классов renesans/auth-storage-auth в старом namespace Renesans\AuthStorage.
 * Классы перенесены в отдельный пакет, чтобы renesans/auth-storage не требовал доменные пакеты.
 */

use Renesans\AuthStorage\Auth\DatabaseApiTokenStore;
use Renesans\AuthStorage\Auth\DatabaseEmailVerificationStore;
use Renesans\AuthStorage\Auth\DatabasePasswordResetStore;
use Renesans\AuthStorage\Auth\DatabaseRememberTokenStore;

$aliases = [
    DatabaseApiTokenStore::class => 'Renesans\AuthStorage\\DatabaseApiTokenStore',
    DatabaseEmailVerificationStore::class => 'Renesans\AuthStorage\\DatabaseEmailVerificationStore',
    DatabasePasswordResetStore::class => 'Renesans\AuthStorage\\DatabasePasswordResetStore',
    DatabaseRememberTokenStore::class => 'Renesans\AuthStorage\\DatabaseRememberTokenStore',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
