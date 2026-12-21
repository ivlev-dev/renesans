<?php

declare(strict_types=1);

namespace Renesans\Application;

use Renesans\DI\Container;
use Renesans\Http\Routing\ServiceResolverInterface;

/**
 * Adapts the DI container to the HTTP router's service resolver contract.
 * By default only explicitly registered services are exposed so DTO
 * constructor parameters can still be mapped from the request body.
 * With $allowAutowire=true (used for controllers) instantiable classes are
 * also resolved through the container.
 */
final class ContainerServiceResolver implements ServiceResolverInterface
{
    public function __construct(
        private readonly Container $container,
        private readonly bool $allowAutowire = false,
    ) {
    }

    public function has(string $id): bool
    {
        if ($this->container->isRegistered($id)) {
            return true;
        }

        return $this->allowAutowire && $this->container->has($id);
    }

    public function get(string $id): mixed
    {
        return $this->container->get($id);
    }
}
