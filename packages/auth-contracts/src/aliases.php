<?php

declare(strict_types=1);

/**
 * BC-алиасы низкоуровневых контрактов renesans/auth-contracts в старом namespace Renesans\Auth.
 * Контракты вынесены из renesans/auth, чтобы auth и auth-rbac могли зависеть от них без цикла.
 */

use Renesans\Auth\Contracts\AuthException;
use Renesans\Auth\Contracts\AuthorizationException;
use Renesans\Auth\Contracts\UserInterface;

$legacyNamespace = 'Renesans' . '\\Auth' . '\\';

$interfaceAliases = [
    UserInterface::class => $legacyNamespace . 'UserInterface',
];

foreach ($interfaceAliases as $original => $alias) {
    if (!interface_exists($alias, false)) {
        class_alias($original, $alias);
    }
}

$classAliases = [
    AuthException::class => $legacyNamespace . 'AuthException',
    AuthorizationException::class => $legacyNamespace . 'AuthorizationException',
];

foreach ($classAliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
