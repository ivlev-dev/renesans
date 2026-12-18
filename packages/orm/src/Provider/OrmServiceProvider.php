<?php

declare(strict_types=1);

namespace Renesans\Orm\Provider;

if (!class_exists(OrmServiceProvider::class, false)) {
    class_alias(\Renesans\Orm\OrmServiceProvider::class, __NAMESPACE__ . '\\OrmServiceProvider');
}
