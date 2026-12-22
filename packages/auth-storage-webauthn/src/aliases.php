<?php

declare(strict_types=1);

/**
 * BC-алиасы публичных классов renesans/auth-storage-webauthn в старом namespace Renesans\AuthStorage.
 * Классы перенесены в отдельный пакет, чтобы renesans/auth-storage не требовал доменные пакеты.
 */

use Renesans\AuthStorage\WebAuthn\DatabaseChallengeStore;
use Renesans\AuthStorage\WebAuthn\DatabaseCredentialStore;

$aliases = [
    DatabaseChallengeStore::class => 'Renesans\AuthStorage\\DatabaseChallengeStore',
    DatabaseCredentialStore::class => 'Renesans\AuthStorage\\DatabaseCredentialStore',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
