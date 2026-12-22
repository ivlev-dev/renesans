<?php

declare(strict_types=1);

/**
 * BC-алиас публичного Gate в старом namespace Renesans\Auth.
 * Реализация Gate и RBAC вынесены в renesans/auth-rbac, чтобы renesans/auth не раздувался доменом авторизации.
 */

use Renesans\Auth\Rbac\Gate;

$legacyNamespace = 'Renesans' . '\\Auth' . '\\';

$aliases = [
    Gate::class => $legacyNamespace . 'Gate',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
