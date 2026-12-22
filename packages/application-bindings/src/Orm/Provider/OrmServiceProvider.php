<?php

declare(strict_types=1);

namespace Renesans\Bindings\Orm\Provider;

if (!class_exists(OrmServiceProvider::class, false)) {
    class_alias(\Renesans\Bindings\Orm\OrmServiceProvider::class, __NAMESPACE__ . '\\OrmServiceProvider');
}
