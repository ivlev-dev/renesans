<?php

declare(strict_types=1);

namespace Renesans\Bindings\RateLimit;

use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Bindings\RateLimit\Internal\ConfigReader;
use Renesans\Bindings\RateLimit\Internal\KeyResolverRegistrar;
use Renesans\Bindings\RateLimit\Internal\MiddlewareRegistrar;
use Renesans\Bindings\RateLimit\Internal\StoreRegistrar;

final class RateLimitServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $config = ConfigReader::readConfig($app);
        $container = $app->getContainer();

        StoreRegistrar::register($app, $config, $container);
        KeyResolverRegistrar::register($app, $config, $container);
        MiddlewareRegistrar::registerOptions($app, $config, $container);
        MiddlewareRegistrar::registerLimiter($app, $config, $container);
        MiddlewareRegistrar::registerMiddleware($app, $config, $container);
    }

    public function boot(Application $app): void
    {
    }
}
