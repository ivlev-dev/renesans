<?php

declare(strict_types=1);

namespace Renesans\Bindings\Features\Internal;

use Renesans\Application\Application;
use Renesans\Features\FeatureException;
use Throwable;

/**
 * @internal
 */
final class ContainerHelper
{
    public static function registerSingleton(Application $app, string $id, callable $factory): void
    {
        $container = $app->getContainer();

        if ($container->isRegistered($id)) {
            return;
        }

        $container->singleton($id, $factory);
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    public static function resolve(Application $app, string $id, string $type): object
    {
        try {
            $service = $app->getContainer()->get($id);
        } catch (Throwable $error) {
            throw new FeatureException(
                sprintf("Unable to resolve features service '%s': %s", $id, $error->getMessage()),
                0,
                $error,
            );
        }

        if (!$service instanceof $type) {
            throw new FeatureException(sprintf("Service '%s' must implement %s", $id, $type));
        }

        return $service;
    }
}
