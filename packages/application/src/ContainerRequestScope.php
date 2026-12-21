<?php

declare(strict_types=1);

namespace Renesans\Application;

use Renesans\DI\Container;
use Renesans\Http\RequestScopeInterface;

/**
 * Adapts Container::withScope() to the HTTP request scope boundary.
 */
final class ContainerRequestScope implements RequestScopeInterface
{
    public function __construct(
        private readonly Container $container,
    ) {
    }

    public function run(callable $callback): mixed
    {
        return $this->container->withScope($callback);
    }
}
