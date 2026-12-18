<?php

declare(strict_types=1);

namespace Renesans\Console\Tests\Fixtures;

use Renesans\Application\AbstractServiceProvider;
use Renesans\Application\Application;
use Renesans\DI\Container;

final class TestCommandProvider extends AbstractServiceProvider
{
    public bool $booted = false;

    public function register(Application $app): void
    {
        $container = $app->getContainer();
        self::registerService($container);
    }

    public function boot(Application $app): void
    {
        $this->booted = true;
    }

    public static function registerService(Container $container): void
    {
        $container->value('console.service', new ServiceCommand(new Dependency()));
    }
}
