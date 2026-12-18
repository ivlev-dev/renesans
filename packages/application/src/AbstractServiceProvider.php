<?php

declare(strict_types=1);

namespace Renesans\Application;

abstract class AbstractServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
    }

    public function boot(Application $app): void
    {
    }
}
