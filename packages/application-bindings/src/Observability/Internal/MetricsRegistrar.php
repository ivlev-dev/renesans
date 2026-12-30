<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability\Internal;

use Renesans\Application\Application;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsMiddlewareOptions;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Metrics\PathNormalizer;
use Renesans\Observability\Metrics\PrometheusHandler;
use Renesans\Observability\Security\EndpointAccessPolicy;
use Throwable;

/**
 * @internal
 */
final class MetricsRegistrar
{
    public static function register(Application $app): void
    {
        ContainerHelper::registerSingleton($app, MetricsRegistry::class, static fn (): MetricsRegistry => new MetricsRegistry());
        ContainerHelper::registerSingleton($app, MetricsHandler::class, static function () use ($app): MetricsHandler {
            $registry = ContainerHelper::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
            $policy = ContainerHelper::resolve($app, EndpointAccessPolicy::class, EndpointAccessPolicy::class);

            return new MetricsHandler($registry, $policy);
        });
        ContainerHelper::registerSingleton($app, PrometheusHandler::class, static function () use ($app): PrometheusHandler {
            $registry = ContainerHelper::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
            $policy = ContainerHelper::resolve($app, EndpointAccessPolicy::class, EndpointAccessPolicy::class);

            return new PrometheusHandler($registry, $policy);
        });
        ContainerHelper::registerSingleton(
            $app,
            MetricsMiddlewareOptions::class,
            static function () use ($app): MetricsMiddlewareOptions {
                $metrics = ConfigReader::section(ConfigReader::config($app), 'metrics');
                $excludePaths = ConfigReader::stringListOption(
                    $metrics,
                    'exclude_paths',
                    ConfigReader::DEFAULT_EXCLUDE_PATHS,
                    "observability.metrics.exclude_paths",
                );
                $unmatchedRoute = ConfigReader::stringOption(
                    $metrics,
                    'unmatched_route',
                    'unmatched',
                    "observability.metrics.unmatched_route",
                );
                $normalizePath = ConfigReader::boolOption(
                    $metrics,
                    'normalize_path',
                    true,
                    "observability.metrics.normalize_path",
                );

                try {
                    return new MetricsMiddlewareOptions(
                        $excludePaths,
                        $unmatchedRoute,
                        $normalizePath ? PathNormalizer::normalize(...) : null,
                    );
                } catch (Throwable $error) {
                    throw new ObservabilityException(
                        'Invalid observability metrics configuration: ' . $error->getMessage(),
                        0,
                        $error,
                    );
                }
            },
        );
        ContainerHelper::registerSingleton($app, MetricsMiddleware::class, static function () use ($app): MetricsMiddleware {
            $registry = ContainerHelper::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
            $options = ContainerHelper::resolve($app, MetricsMiddlewareOptions::class, MetricsMiddlewareOptions::class);

            return new MetricsMiddleware($registry, $options);
        });
    }
}
