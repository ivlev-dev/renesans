<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

interface RevisionAwareAccessControlRegistryInterface extends AccessControlRegistryInterface
{
    public function revision(): int;
}
