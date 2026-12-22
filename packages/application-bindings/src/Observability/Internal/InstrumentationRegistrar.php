<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability\Internal;

use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Database\ConnectionInterface;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Instrumentation\InstrumentedConnection;
use Renesans\Observability\Instrumentation\InstrumentedHttpClient;
use Renesans\Observability\Instrumentation\InstrumentedQueueDriver;
use Renesans\Observability\Instrumentation\InstrumentedRedisClient;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tracing\TraceContextPropagator;
use Renesans\Observability\Tracing\Tracer;
use Renesans\Queue\QueueDriverInterface;
use Renesans\Queue\QueueManager;
use Renesans\Redis\RedisClient;

/**
 * @internal
 */
final class InstrumentationRegistrar
{
    public static function register(Application $app): void
    {
        $instrumentation = InstrumentationFactory::instrumentationConfig($app);

        if ($instrumentation === []) {
            return;
        }

        $database = InstrumentationFactory::enabledInstrumentationEntry($instrumentation, 'database', InstrumentedConnection::class);

        if ($database !== null) {
            ContainerHelper::registerSingleton(
                $app,
                InstrumentedConnection::class,
                static function () use ($app, $database): ConnectionInterface {
                    $inner = InstrumentationFactory::resolveDependency(
                        $app,
                        $database['config'],
                        ['connection', 'inner'],
                        ConnectionInterface::class,
                        'database',
                    );
                    $metrics = ContainerHelper::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
                    $tracer = ContainerHelper::resolve($app, Tracer::class, Tracer::class);
                    $decorator = InstrumentationFactory::buildDecorator(
                        $app,
                        $database['class'],
                        InstrumentedConnection::class,
                        static fn (): object => new InstrumentedConnection($inner, $metrics, $tracer),
                        [$inner, $metrics, $tracer],
                    );

                    if (!$decorator instanceof ConnectionInterface) {
                        throw new ObservabilityException(sprintf(
                            "Observability database instrumentation class '%s' must implement %s",
                            $database['class'],
                            ConnectionInterface::class,
                        ));
                    }

                    return $decorator;
                },
            );
        }

        $queue = InstrumentationFactory::enabledInstrumentationEntry($instrumentation, 'queue', InstrumentedQueueDriver::class);

        if ($queue !== null) {
            ContainerHelper::registerSingleton(
                $app,
                InstrumentedQueueDriver::class,
                static function () use ($app, $queue): QueueDriverInterface {
                    $inner = InstrumentationFactory::resolveDependency(
                        $app,
                        $queue['config'],
                        ['driver', 'inner'],
                        QueueDriverInterface::class,
                        'queue',
                        static function () use ($app): ?object {
                            $container = $app->getContainer();

                            if (!$container->isRegistered(QueueManager::class)) {
                                return null;
                            }

                            $manager = $container->get(QueueManager::class);

                            if (!$manager instanceof QueueManager) {
                                throw new ObservabilityException(
                                    'QueueManager service must be an instance of ' . QueueManager::class,
                                );
                            }

                            return $manager->connection();
                        },
                    );
                    $metrics = ContainerHelper::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
                    $tracer = ContainerHelper::resolve($app, Tracer::class, Tracer::class);
                    $logger = $app->getContainer()->isRegistered(LoggerInterface::class)
                        ? ContainerHelper::resolve($app, LoggerInterface::class, LoggerInterface::class)
                        : null;
                    $decorator = InstrumentationFactory::buildDecorator(
                        $app,
                        $queue['class'],
                        InstrumentedQueueDriver::class,
                        static fn (): object => new InstrumentedQueueDriver($inner, $metrics, $tracer, $logger),
                        [$inner, $metrics, $tracer, $logger],
                    );

                    if (!$decorator instanceof QueueDriverInterface) {
                        throw new ObservabilityException(sprintf(
                            "Observability queue instrumentation class '%s' must implement %s",
                            $queue['class'],
                            QueueDriverInterface::class,
                        ));
                    }

                    return $decorator;
                },
            );
        }

        $httpClient = InstrumentationFactory::enabledInstrumentationEntry($instrumentation, 'http_client', InstrumentedHttpClient::class);

        if ($httpClient !== null) {
            ContainerHelper::registerSingleton(
                $app,
                InstrumentedHttpClient::class,
                static function () use ($app, $httpClient): ClientInterface {
                    $inner = InstrumentationFactory::resolveDependency(
                        $app,
                        $httpClient['config'],
                        ['client', 'inner'],
                        ClientInterface::class,
                        'http_client',
                    );
                    $metrics = ContainerHelper::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
                    $tracer = ContainerHelper::resolve($app, Tracer::class, Tracer::class);
                    $propagator = ContainerHelper::resolve($app, TraceContextPropagator::class, TraceContextPropagator::class);
                    $decorator = InstrumentationFactory::buildDecorator(
                        $app,
                        $httpClient['class'],
                        InstrumentedHttpClient::class,
                        static fn (): object => new InstrumentedHttpClient($inner, $metrics, $tracer, $propagator),
                        [$inner, $metrics, $tracer, $propagator],
                    );

                    if (!$decorator instanceof ClientInterface) {
                        throw new ObservabilityException(sprintf(
                            "Observability HTTP client instrumentation class '%s' must implement %s",
                            $httpClient['class'],
                            ClientInterface::class,
                        ));
                    }

                    return $decorator;
                },
            );
        }

        $redis = InstrumentationFactory::enabledInstrumentationEntry($instrumentation, 'redis', InstrumentedRedisClient::class);

        if ($redis !== null) {
            ContainerHelper::registerSingleton(
                $app,
                InstrumentedRedisClient::class,
                static function () use ($app, $redis): object {
                    $inner = InstrumentationFactory::resolveDependency(
                        $app,
                        $redis['config'],
                        ['client', 'inner'],
                        RedisClient::class,
                        'redis',
                    );
                    $metrics = ContainerHelper::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
                    $tracer = ContainerHelper::resolve($app, Tracer::class, Tracer::class);
                    $decorator = InstrumentationFactory::buildDecorator(
                        $app,
                        $redis['class'],
                        InstrumentedRedisClient::class,
                        static fn (): object => new InstrumentedRedisClient($inner, $metrics, $tracer),
                        [$inner, $metrics, $tracer],
                    );

                    if (!$decorator instanceof InstrumentedRedisClient && !$decorator instanceof RedisClient) {
                        throw new ObservabilityException(sprintf(
                            "Observability Redis instrumentation class '%s' must be %s or %s",
                            $redis['class'],
                            InstrumentedRedisClient::class,
                            RedisClient::class,
                        ));
                    }

                    return $decorator;
                },
            );
        }
    }
}
