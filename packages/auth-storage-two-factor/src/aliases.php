<?php

declare(strict_types=1);

/**
 * BC-алиасы публичных классов renesans/auth-storage-two-factor в старом namespace Renesans\AuthStorage.
 * Классы перенесены в отдельный пакет, чтобы renesans/auth-storage не требовал доменные пакеты.
 */

use Renesans\AuthStorage\TwoFactor\DatabaseTwoFactorStore;
use Renesans\AuthStorage\TwoFactor\DatabaseRecoveryCodeStore;
use Renesans\AuthStorage\TwoFactor\DatabaseTimeStepStore;

$aliases = [
    DatabaseTwoFactorStore::class => 'Renesans\AuthStorage\\DatabaseTwoFactorStore',
    DatabaseRecoveryCodeStore::class => 'Renesans\AuthStorage\\DatabaseRecoveryCodeStore',
    DatabaseTimeStepStore::class => 'Renesans\AuthStorage\\DatabaseTimeStepStore',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
