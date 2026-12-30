<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability\Internal;

use Renesans\Application\Application;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;
use Renesans\Observability\Security\EndpointAccessPolicy;

/**
 * @internal
 */
final class HealthRegistrar
{
    public static function register(Application $app): void
    {
        ContainerHelper::registerSingleton($app, HealthRegistry::class, static function () use ($app): HealthRegistry {
            $health = ConfigReader::section(ConfigReader::config($app), 'health');
            $registry = new HealthRegistry();

            foreach (self::resolveHealthChecks($app, $health) as $check) {
                $registry->register($check);
            }

            return $registry;
        });

        ContainerHelper::registerSingleton($app, LivenessHandler::class, static function () use ($app): LivenessHandler {
            $policy = ContainerHelper::resolve($app, EndpointAccessPolicy::class, EndpointAccessPolicy::class);

            return new LivenessHandler($policy);
        });

        ContainerHelper::registerSingleton($app, ReadinessHandler::class, static function () use ($app): ReadinessHandler {
            $health = ConfigReader::section(ConfigReader::config($app), 'health');
            $registry = ContainerHelper::resolve($app, HealthRegistry::class, HealthRegistry::class);
            $includeMessages = ConfigReader::boolOption(
                $health,
                'include_messages',
                false,
                "observability.health.include_messages",
            );
            $includeDetails = ConfigReader::boolOption(
                $health,
                'include_details',
                false,
                "observability.health.include_details",
            );
            $policy = ContainerHelper::resolve($app, EndpointAccessPolicy::class, EndpointAccessPolicy::class);

            return new ReadinessHandler($registry, $includeMessages, $includeDetails, $policy);
        });
    }

    /**
     * @param array<string, mixed> $health
     * @return list<HealthCheckInterface>
     */
    private static function resolveHealthChecks(Application $app, array $health): array
    {
        $checks = $health['checks'] ?? null;

        if ($checks === null) {
            return [];
        }

        if (!is_array($checks)) {
            throw new ObservabilityException("Configuration 'observability.health.checks' must be an array");
        }

        $resolved = [];

        foreach ($checks as $index => $check) {
            if ($check instanceof HealthCheckInterface) {
                $resolved[] = $check;
                continue;
            }

            if (is_string($check) && trim($check) !== '') {
                $resolved[] = ContainerHelper::resolve($app, trim($check), HealthCheckInterface::class);
                continue;
            }

            throw new ObservabilityException(sprintf(
                "Configuration 'observability.health.checks' item %s must be a HealthCheckInterface instance or service id",
                (string) $index,
            ));
        }

        return $resolved;
    }
}
