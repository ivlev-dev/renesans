<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability;

use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Observability\AccessLog\AccessLogFormat;
use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\AccessLog\AccessLogOptions;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Database\ConnectionInterface;
use Renesans\Observability\Health\ReadinessHandler;
use Renesans\Observability\Instrumentation\InstrumentedConnection;
use Renesans\Observability\Instrumentation\InstrumentedHttpClient;
use Renesans\Observability\Instrumentation\InstrumentedQueueDriver;
use Renesans\Observability\Instrumentation\InstrumentedRedisClient;
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsMiddlewareOptions;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Metrics\PathNormalizer;
use Renesans\Observability\Metrics\PrometheusHandler;
use Renesans\Observability\Otlp\OtlpExporter;
use Renesans\Observability\Otlp\OtlpExporterOptions;
use Renesans\Observability\Otlp\OtlpSpanExporter;
use Renesans\Observability\Tracing\AlwaysOffSampler;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\ClockInterface;
use Renesans\Observability\Tracing\SamplerInterface;
use Renesans\Observability\Tracing\SpanProcessorInterface;
use Renesans\Observability\Tracing\SystemClock;
use Renesans\Observability\Tracing\TraceContextPropagator;
use Renesans\Observability\Tracing\TraceIdRatioBasedSampler;
use Renesans\Observability\Tracing\Tracer;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Observability\Tracing\TracingMiddleware;
use Renesans\Queue\QueueDriverInterface;
use Renesans\Queue\QueueManager;
use Renesans\Redis\RedisClient;
use Throwable;

final class ObservabilityServiceProvider implements ServiceProviderInterface
{
    /**
     * @var list<string>
     */
    private const DEFAULT_EXCLUDE_PATHS = ['/health', '/health/live', '/health/ready', '/metrics'];

    public function register(Application $app): void
    {
        self::config($app);

        $container = $app->getContainer();
        $preRegisteredOtlpProcessor = $container->isRegistered(OtlpSpanExporter::class);

        self::registerHealth($app);
        self::registerMetrics($app);
        self::registerTracing($app, $preRegisteredOtlpProcessor);
        self::registerAccessLog($app);
        self::registerInstrumentation($app);
    }

    private static function registerHealth(Application $app): void
    {
        self::registerSingleton($app, HealthRegistry::class, static function () use ($app): HealthRegistry {
            $health = self::section(self::config($app), 'health');
            $registry = new HealthRegistry();

            foreach (self::resolveHealthChecks($app, $health) as $check) {
                $registry->register($check);
            }

            return $registry;
        });

        self::registerSingleton($app, LivenessHandler::class, static fn (): LivenessHandler => new LivenessHandler());

        self::registerSingleton($app, ReadinessHandler::class, static function () use ($app): ReadinessHandler {
            $health = self::section(self::config($app), 'health');
            $registry = self::resolve($app, HealthRegistry::class, HealthRegistry::class);
            $includeMessages = self::boolOption(
                $health,
                'include_messages',
                false,
                "observability.health.include_messages",
            );
            $includeDetails = self::boolOption(
                $health,
                'include_details',
                false,
                "observability.health.include_details",
            );

            return new ReadinessHandler($registry, $includeMessages, $includeDetails);
        });
    }

    private static function registerMetrics(Application $app): void
    {
        self::registerSingleton($app, MetricsRegistry::class, static fn (): MetricsRegistry => new MetricsRegistry());
        self::registerSingleton($app, MetricsHandler::class, static function () use ($app): MetricsHandler {
            return new MetricsHandler(self::resolve($app, MetricsRegistry::class, MetricsRegistry::class));
        });
        self::registerSingleton($app, PrometheusHandler::class, static function () use ($app): PrometheusHandler {
            return new PrometheusHandler(self::resolve($app, MetricsRegistry::class, MetricsRegistry::class));
        });
        self::registerSingleton(
            $app,
            MetricsMiddlewareOptions::class,
            static function () use ($app): MetricsMiddlewareOptions {
                $metrics = self::section(self::config($app), 'metrics');
                $excludePaths = self::stringListOption(
                    $metrics,
                    'exclude_paths',
                    self::DEFAULT_EXCLUDE_PATHS,
                    "observability.metrics.exclude_paths",
                );
                $unmatchedRoute = self::stringOption(
                    $metrics,
                    'unmatched_route',
                    'unmatched',
                    "observability.metrics.unmatched_route",
                );
                $normalizePath = self::boolOption(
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
        self::registerSingleton($app, MetricsMiddleware::class, static function () use ($app): MetricsMiddleware {
            $registry = self::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
            $options = self::resolve($app, MetricsMiddlewareOptions::class, MetricsMiddlewareOptions::class);

            return new MetricsMiddleware($registry, $options);
        });
    }

    private static function registerTracing(Application $app, bool $preRegisteredOtlpProcessor): void
    {
        self::registerSingleton(
            $app,
            TraceContextPropagator::class,
            static fn (): TraceContextPropagator => new TraceContextPropagator(),
        );
        self::registerSingleton(
            $app,
            OtlpExporterOptions::class,
            static function () use ($app): OtlpExporterOptions {
                return self::buildOtlpExporterOptions($app);
            },
        );
        self::registerSingleton($app, OtlpExporter::class, static function () use ($app): OtlpExporter {
            $tracing = self::section(self::config($app), 'tracing');
            $otlp = self::otlpConfig($tracing);
            $options = self::resolve($app, OtlpExporterOptions::class, OtlpExporterOptions::class);
            $client = self::resolveOtlpClient($app, $otlp);

            try {
                return new OtlpExporter($client, $options);
            } catch (Throwable $error) {
                throw new ObservabilityException(
                    'Invalid observability OTLP configuration: ' . $error->getMessage(),
                    0,
                    $error,
                );
            }
        });
        self::registerSingleton($app, OtlpSpanExporter::class, static function () use ($app): OtlpSpanExporter {
            $tracing = self::section(self::config($app), 'tracing');
            $otlp = self::otlpConfig($tracing);
            $exporter = self::resolve($app, OtlpExporter::class, OtlpExporter::class);
            $batchSize = self::intOption(
                $otlp,
                'batch_size',
                64,
                "observability.tracing.otlp.batch_size",
            );
            $maxQueueSize = self::intOption(
                $otlp,
                'max_queue_size',
                2048,
                "observability.tracing.otlp.max_queue_size",
            );

            try {
                return new OtlpSpanExporter($exporter, $batchSize, $maxQueueSize);
            } catch (Throwable $error) {
                throw new ObservabilityException(
                    'Invalid observability OTLP batch configuration: ' . $error->getMessage(),
                    0,
                    $error,
                );
            }
        });
        self::registerSingleton(
            $app,
            TracerProvider::class,
            static function () use ($app, $preRegisteredOtlpProcessor): TracerProvider {
                $tracing = self::section(self::config($app), 'tracing');
                $sampler = self::resolveSampler($app, $tracing);
                $clock = self::resolveClock($app, $tracing);
                $processors = self::resolveProcessors($app, $tracing, $preRegisteredOtlpProcessor);

                try {
                    $provider = new TracerProvider($sampler, $clock, $processors);
                } catch (Throwable $error) {
                    throw new ObservabilityException(
                        'Invalid observability tracing configuration: ' . $error->getMessage(),
                        0,
                        $error,
                    );
                }

                $app->onShutdown(static function () use ($provider): void {
                    $provider->shutdown();
                });

                return $provider;
            },
        );
        self::registerSingleton($app, Tracer::class, static function () use ($app): Tracer {
            $tracing = self::section(self::config($app), 'tracing');
            $provider = self::resolve($app, TracerProvider::class, TracerProvider::class);

            return $provider->getTracer(
                self::serviceName($app, $tracing),
                self::optionalStringOption($tracing, 'service_version', "observability.tracing.service_version")
                    ?? self::optionalStringOption($tracing, 'version', "observability.tracing.version"),
            );
        });
        self::registerSingleton($app, TracingMiddleware::class, static function () use ($app): TracingMiddleware {
            $tracing = self::section(self::config($app), 'tracing');
            $tracer = self::resolve($app, Tracer::class, Tracer::class);
            $propagator = self::resolve($app, TraceContextPropagator::class, TraceContextPropagator::class);
            $injectResponseHeader = self::boolOption(
                $tracing,
                'inject_response_header',
                true,
                "observability.tracing.inject_response_header",
            );

            return new TracingMiddleware($tracer, $propagator, $injectResponseHeader);
        });
    }

    private static function registerAccessLog(Application $app): void
    {
        self::registerSingleton(
            $app,
            AccessLogOptions::class,
            static function () use ($app): AccessLogOptions {
                $accessLog = self::section(self::config($app), 'access_log');
                $level = self::stringOption(
                    $accessLog,
                    'level',
                    'info',
                    "observability.access_log.level",
                );
                $format = self::resolveAccessLogFormat($accessLog);
                $excludePaths = self::stringListOption(
                    $accessLog,
                    'exclude_paths',
                    self::DEFAULT_EXCLUDE_PATHS,
                    "observability.access_log.exclude_paths",
                );
                $trustedProxies = self::stringListOption(
                    $accessLog,
                    'trusted_proxies',
                    [],
                    "observability.access_log.trusted_proxies",
                );

                try {
                    return new AccessLogOptions($level, $format, $excludePaths, $trustedProxies);
                } catch (Throwable $error) {
                    throw new ObservabilityException(
                        'Invalid observability access log configuration: ' . $error->getMessage(),
                        0,
                        $error,
                    );
                }
            },
        );
        self::registerSingleton($app, AccessLogMiddleware::class, static function () use ($app): AccessLogMiddleware {
            $accessLog = self::section(self::config($app), 'access_log');
            $logger = self::resolveAccessLogLogger($app, $accessLog);
            $options = self::resolve($app, AccessLogOptions::class, AccessLogOptions::class);

            return new AccessLogMiddleware($logger, $options);
        });
    }

    public function boot(Application $app): void
    {
    }

    private static function registerInstrumentation(Application $app): void
    {
        $instrumentation = self::instrumentationConfig($app);

        if ($instrumentation === []) {
            return;
        }

        $database = self::enabledInstrumentationEntry($instrumentation, 'database', InstrumentedConnection::class);

        if ($database !== null) {
            self::registerSingleton(
                $app,
                InstrumentedConnection::class,
                static function () use ($app, $database): ConnectionInterface {
                    $inner = self::resolveInstrumentationDependency(
                        $app,
                        $database['config'],
                        ['connection', 'inner'],
                        ConnectionInterface::class,
                        'database',
                    );
                    $metrics = self::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
                    $tracer = self::resolve($app, Tracer::class, Tracer::class);
                    $decorator = self::buildInstrumentationDecorator(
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

        $queue = self::enabledInstrumentationEntry($instrumentation, 'queue', InstrumentedQueueDriver::class);

        if ($queue !== null) {
            self::registerSingleton(
                $app,
                InstrumentedQueueDriver::class,
                static function () use ($app, $queue): QueueDriverInterface {
                    $inner = self::resolveInstrumentationDependency(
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
                    $metrics = self::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
                    $tracer = self::resolve($app, Tracer::class, Tracer::class);
                    $logger = $app->getContainer()->isRegistered(LoggerInterface::class)
                        ? self::resolve($app, LoggerInterface::class, LoggerInterface::class)
                        : null;
                    $decorator = self::buildInstrumentationDecorator(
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

        $httpClient = self::enabledInstrumentationEntry($instrumentation, 'http_client', InstrumentedHttpClient::class);

        if ($httpClient !== null) {
            self::registerSingleton(
                $app,
                InstrumentedHttpClient::class,
                static function () use ($app, $httpClient): ClientInterface {
                    $inner = self::resolveInstrumentationDependency(
                        $app,
                        $httpClient['config'],
                        ['client', 'inner'],
                        ClientInterface::class,
                        'http_client',
                    );
                    $metrics = self::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
                    $tracer = self::resolve($app, Tracer::class, Tracer::class);
                    $propagator = self::resolve($app, TraceContextPropagator::class, TraceContextPropagator::class);
                    $decorator = self::buildInstrumentationDecorator(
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

        $redis = self::enabledInstrumentationEntry($instrumentation, 'redis', InstrumentedRedisClient::class);

        if ($redis !== null) {
            self::registerSingleton(
                $app,
                InstrumentedRedisClient::class,
                static function () use ($app, $redis): object {
                    $inner = self::resolveInstrumentationDependency(
                        $app,
                        $redis['config'],
                        ['client', 'inner'],
                        RedisClient::class,
                        'redis',
                    );
                    $metrics = self::resolve($app, MetricsRegistry::class, MetricsRegistry::class);
                    $tracer = self::resolve($app, Tracer::class, Tracer::class);
                    $decorator = self::buildInstrumentationDecorator(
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

    /**
     * @return array<string, mixed>
     */
    private static function instrumentationConfig(Application $app): array
    {
        $config = self::config($app);
        $value = $config['instrumentation'] ?? null;

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new ObservabilityException("Configuration 'observability.instrumentation' must be an array");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $instrumentation
     * @return array{config: array<string, mixed>, class: string}|null
     */
    private static function enabledInstrumentationEntry(
        array $instrumentation,
        string $name,
        string $defaultClass,
    ): ?array {
        if (!array_key_exists($name, $instrumentation) || $instrumentation[$name] === null) {
            return null;
        }

        $value = $instrumentation[$name];

        if (!is_array($value)) {
            throw new ObservabilityException(sprintf(
                "Configuration 'observability.instrumentation.%s' must be an array",
                $name,
            ));
        }

        /** @var array<string, mixed> $value */
        $enabled = self::boolOption(
            $value,
            'enabled',
            false,
            "observability.instrumentation.$name.enabled",
        );
        $class = self::stringOption(
            $value,
            'class',
            $defaultClass,
            "observability.instrumentation.$name.class",
        );

        if (!$enabled) {
            return null;
        }

        if (!class_exists($class)) {
            throw new ObservabilityException(sprintf(
                "Observability instrumentation class '%s' for '%s' does not exist",
                $class,
                $name,
            ));
        }

        return ['config' => $value, 'class' => $class];
    }

    /**
     * @template T of object
     * @param array<string, mixed> $config
     * @param list<string> $keys
     * @param class-string<T> $expectedType
     * @param (callable(): ?object)|null $fallback
     * @return T
     */
    private static function resolveInstrumentationDependency(
        Application $app,
        array $config,
        array $keys,
        string $expectedType,
        string $domain,
        ?callable $fallback = null,
    ): object {
        $value = null;
        $configured = false;

        foreach ($keys as $key) {
            if (array_key_exists($key, $config) && $config[$key] !== null) {
                $value = $config[$key];
                $configured = true;
                break;
            }
        }

        if (!$configured) {
            $container = $app->getContainer();

            if ($container->isRegistered($expectedType)) {
                $value = $container->get($expectedType);
            } elseif ($fallback !== null) {
                $value = $fallback();
            }

            if ($value === null) {
                throw new ObservabilityException(sprintf(
                    "Observability %s instrumentation requires a configured or registered %s dependency",
                    $domain,
                    $expectedType,
                ));
            }
        } elseif (is_string($value)) {
            $id = trim($value);

            if ($id === '') {
                throw new ObservabilityException(sprintf(
                    "Configuration 'observability.instrumentation.%s' dependency service id must be non-empty",
                    $domain,
                ));
            }

            try {
                $value = $app->getContainer()->get($id);
            } catch (Throwable $error) {
                throw new ObservabilityException(
                    sprintf(
                        "Unable to resolve observability %s instrumentation dependency '%s': %s",
                        $domain,
                        $id,
                        $error->getMessage(),
                    ),
                    0,
                    $error,
                );
            }
        }

        if (!is_object($value) || !$value instanceof $expectedType) {
            throw new ObservabilityException(sprintf(
                'Observability %s instrumentation dependency must implement %s',
                $domain,
                $expectedType,
            ));
        }

        return $value;
    }

    /**
     * @param list<mixed> $arguments
     */
    private static function buildInstrumentationDecorator(
        Application $app,
        string $class,
        string $defaultClass,
        callable $defaultFactory,
        array $arguments,
    ): object {
        if ($class === $defaultClass) {
            return $defaultFactory();
        }

        $container = $app->getContainer();

        if ($container->isRegistered($class)) {
            try {
                $service = $container->get($class);
            } catch (Throwable $error) {
                throw new ObservabilityException(
                    sprintf("Unable to resolve observability instrumentation service '%s': %s", $class, $error->getMessage()),
                    0,
                    $error,
                );
            }

            if (!is_object($service)) {
                throw new ObservabilityException(sprintf(
                    "Observability instrumentation service '%s' must be an object",
                    $class,
                ));
            }

            return $service;
        }

        try {
            /** @var class-string $class */
            return new $class(...$arguments);
        } catch (Throwable $error) {
            throw new ObservabilityException(
                sprintf("Unable to create observability instrumentation '%s': %s", $class, $error->getMessage()),
                0,
                $error,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(Application $app): array
    {
        $value = $app->getConfig()->get('observability');

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new ObservabilityException("Configuration 'observability' must be an array");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function section(array $config, string $key): array
    {
        $value = $config[$key] ?? null;

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new ObservabilityException(sprintf("Configuration 'observability.%s' must be an array", $key));
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $tracing
     * @return array<string, mixed>
     */
    private static function otlpConfig(array $tracing): array
    {
        $value = $tracing['otlp'] ?? null;

        if ($value === null || is_bool($value)) {
            return [];
        }

        if (!is_array($value)) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.otlp' must be an array or boolean",
            );
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function registerSingleton(Application $app, string $id, callable $factory): void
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
    private static function resolve(Application $app, string $id, string $type): object
    {
        try {
            $service = $app->getContainer()->get($id);
        } catch (Throwable $error) {
            throw new ObservabilityException(
                sprintf("Unable to resolve observability service '%s': %s", $id, $error->getMessage()),
                0,
                $error,
            );
        }

        if (!$service instanceof $type) {
            throw new ObservabilityException(sprintf("Service '%s' must implement %s", $id, $type));
        }

        return $service;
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
                $resolved[] = self::resolve($app, trim($check), HealthCheckInterface::class);
                continue;
            }

            throw new ObservabilityException(sprintf(
                "Configuration 'observability.health.checks' item %s must be a HealthCheckInterface instance or service id",
                (string) $index,
            ));
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $tracing
     */
    private static function resolveSampler(Application $app, array $tracing): SamplerInterface
    {
        $container = $app->getContainer();

        if ($container->isRegistered(SamplerInterface::class)) {
            return self::resolve($app, SamplerInterface::class, SamplerInterface::class);
        }

        if (!array_key_exists('sampler', $tracing) || $tracing['sampler'] === null) {
            $ratio = $tracing['sample_rate'] ?? $tracing['ratio'] ?? null;

            if ($ratio === null) {
                return new AlwaysOnSampler();
            }

            return self::ratioSampler($ratio);
        }

        $sampler = $tracing['sampler'];

        if ($sampler instanceof SamplerInterface) {
            return $sampler;
        }

        if (is_string($sampler)) {
            return self::namedSampler($sampler, self::ratioValue($tracing));
        }

        if (is_array($sampler)) {
            $driver = $sampler['type'] ?? $sampler['driver'] ?? null;

            if (!is_string($driver) || trim($driver) === '') {
                throw new ObservabilityException(
                    "Configuration 'observability.tracing.sampler' must contain a non-empty type or driver",
                );
            }

            $ratio = $sampler['ratio'] ?? $sampler['sample_rate'] ?? null;

            return self::namedSampler($driver, $ratio);
        }

        throw new ObservabilityException(
            "Configuration 'observability.tracing.sampler' must be a SamplerInterface, string or array",
        );
    }

    private static function namedSampler(string $driver, mixed $ratio): SamplerInterface
    {
        $normalized = strtolower(trim($driver));

        return match ($normalized) {
            'always_on', 'alwayson', 'on', 'always' => new AlwaysOnSampler(),
            'always_off', 'alwaysoff', 'off', 'never' => new AlwaysOffSampler(),
            'ratio', 'traceidratio', 'trace_id_ratio' => self::ratioSampler(
                $ratio ?? throw new ObservabilityException(
                    "Configuration 'observability.tracing.sampler' ratio is required for the ratio sampler",
                ),
            ),
            default => throw new ObservabilityException(
                sprintf("Unsupported observability tracing sampler '%s'", $driver),
            ),
        };
    }

    /**
     * @param array<string, mixed> $tracing
     */
    private static function ratioValue(array $tracing): mixed
    {
        return $tracing['sample_rate'] ?? $tracing['ratio'] ?? null;
    }

    private static function ratioSampler(mixed $ratio): TraceIdRatioBasedSampler
    {
        if (!is_int($ratio) && !is_float($ratio) && !is_string($ratio)) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.ratio' must be a number between 0 and 1",
            );
        }

        if (is_string($ratio) && !is_numeric($ratio)) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.ratio' must be a number between 0 and 1",
            );
        }

        $value = (float) $ratio;

        if (!is_finite($value) || $value < 0.0 || $value > 1.0) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.ratio' must be between 0 and 1",
            );
        }

        return new TraceIdRatioBasedSampler($value);
    }

    /**
     * @param array<string, mixed> $tracing
     */
    private static function resolveClock(Application $app, array $tracing): ClockInterface
    {
        $clock = $tracing['clock'] ?? null;

        if ($clock instanceof ClockInterface) {
            return $clock;
        }

        if (is_string($clock) && trim($clock) !== '') {
            return self::resolve($app, trim($clock), ClockInterface::class);
        }

        if ($clock !== null) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.clock' must be a ClockInterface instance or service id",
            );
        }

        $container = $app->getContainer();

        if ($container->isRegistered(ClockInterface::class)) {
            return self::resolve($app, ClockInterface::class, ClockInterface::class);
        }

        return new SystemClock();
    }

    /**
     * @param array<string, mixed> $tracing
     * @return list<SpanProcessorInterface>
     */
    private static function resolveProcessors(
        Application $app,
        array $tracing,
        bool $preRegisteredOtlpProcessor,
    ): array {
        $processors = [];
        $configured = $tracing['processors'] ?? null;

        if ($configured !== null) {
            if (!is_array($configured)) {
                throw new ObservabilityException("Configuration 'observability.tracing.processors' must be an array");
            }

            foreach ($configured as $index => $processor) {
                if ($processor instanceof SpanProcessorInterface) {
                    $processors[] = $processor;
                    continue;
                }

                if (is_string($processor) && trim($processor) !== '') {
                    $processors[] = self::resolve($app, trim($processor), SpanProcessorInterface::class);
                    continue;
                }

                throw new ObservabilityException(sprintf(
                    "Configuration 'observability.tracing.processors' item %s must be a SpanProcessorInterface instance or service id",
                    (string) $index,
                ));
            }
        }

        $otlp = $tracing['otlp'] ?? null;
        $enabled = match (true) {
            $otlp === null => $preRegisteredOtlpProcessor,
            is_bool($otlp) => $otlp,
            is_array($otlp) => self::boolOption(
                $otlp,
                'enabled',
                true,
                "observability.tracing.otlp.enabled",
            ),
            default => throw new ObservabilityException(
                "Configuration 'observability.tracing.otlp' must be an array or boolean",
            ),
        };

        if ($enabled) {
            $processors[] = self::resolve($app, OtlpSpanExporter::class, OtlpSpanExporter::class);
        }

        return $processors;
    }

    private static function buildOtlpExporterOptions(Application $app): OtlpExporterOptions
    {
        $tracing = self::section(self::config($app), 'tracing');
        $otlp = self::otlpConfig($tracing);
        $serviceName = self::serviceName($app, $tracing);
        $serviceVersion = self::optionalStringOption(
            $tracing,
            'service_version',
            "observability.tracing.service_version",
        ) ?? self::optionalStringOption($tracing, 'version', "observability.tracing.version");
        $endpoint = self::stringOption(
            $otlp,
            'endpoint',
            'http://localhost:4318',
            "observability.tracing.otlp.endpoint",
        );
        $timeout = self::floatOption(
            $otlp,
            'timeout',
            5.0,
            "observability.tracing.otlp.timeout",
        );
        $headers = $otlp['headers'] ?? [];
        $resourceAttributes = $otlp['resource_attributes'] ?? [];

        if (!is_array($headers)) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.otlp.headers' must be an array",
            );
        }

        if (!is_array($resourceAttributes)) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.otlp.resource_attributes' must be an array",
            );
        }

        $scopeName = self::stringOption(
            $otlp,
            'scope_name',
            $serviceName,
            "observability.tracing.otlp.scope_name",
        );
        $scopeVersion = self::optionalStringOption(
            $otlp,
            'scope_version',
            "observability.tracing.otlp.scope_version",
        ) ?? $serviceVersion;

        try {
            return new OtlpExporterOptions(
                endpoint: $endpoint,
                headers: $headers,
                timeout: $timeout,
                serviceName: $serviceName,
                resourceAttributes: $resourceAttributes,
                scopeName: $scopeName,
                scopeVersion: $scopeVersion,
            );
        } catch (Throwable $error) {
            throw new ObservabilityException(
                'Invalid observability OTLP configuration: ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }

    /**
     * @param array<string, mixed> $otlp
     */
    private static function resolveOtlpClient(Application $app, array $otlp): ?ClientInterface
    {
        $client = $otlp['client'] ?? null;

        if ($client instanceof ClientInterface) {
            return $client;
        }

        if (is_string($client) && trim($client) !== '') {
            return self::resolve($app, trim($client), ClientInterface::class);
        }

        if ($client !== null) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.otlp.client' must be a ClientInterface instance or service id",
            );
        }

        $container = $app->getContainer();

        if ($container->isRegistered(ClientInterface::class)) {
            return self::resolve($app, ClientInterface::class, ClientInterface::class);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $accessLog
     */
    private static function resolveAccessLogFormat(array $accessLog): AccessLogFormat
    {
        if (!array_key_exists('format', $accessLog) || $accessLog['format'] === null) {
            return AccessLogFormat::Json;
        }

        $format = $accessLog['format'];

        if ($format instanceof AccessLogFormat) {
            return $format;
        }

        if (!is_string($format)) {
            throw new ObservabilityException(
                "Configuration 'observability.access_log.format' must be 'json', 'logfmt' or AccessLogFormat",
            );
        }

        $resolved = AccessLogFormat::tryFrom(strtolower(trim($format)));

        if ($resolved === null) {
            throw new ObservabilityException(
                sprintf("Unsupported observability access log format '%s'", $format),
            );
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $accessLog
     */
    private static function resolveAccessLogLogger(Application $app, array $accessLog): LoggerInterface
    {
        $logger = $accessLog['logger'] ?? null;

        if ($logger instanceof LoggerInterface) {
            return $logger;
        }

        if (is_string($logger) && trim($logger) !== '') {
            return self::resolve($app, trim($logger), LoggerInterface::class);
        }

        if ($logger !== null) {
            throw new ObservabilityException(
                "Configuration 'observability.access_log.logger' must be a LoggerInterface instance or service id",
            );
        }

        $container = $app->getContainer();

        if ($container->isRegistered(LoggerInterface::class)) {
            return self::resolve($app, LoggerInterface::class, LoggerInterface::class);
        }

        return new NullLogger();
    }

    /**
     * @param array<string, mixed> $tracing
     */
    private static function serviceName(Application $app, array $tracing): string
    {
        if (array_key_exists('service_name', $tracing)) {
            $name = $tracing['service_name'];

            if (!is_string($name) || trim($name) === '') {
                throw new ObservabilityException(
                    "Configuration 'observability.tracing.service_name' must be a non-empty string",
                );
            }

            return $name;
        }

        $appName = $app->config('app.name');

        if (is_string($appName) && trim($appName) !== '') {
            return $appName;
        }

        return 'renesans';
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function boolOption(array $config, string $key, bool $default, string $path): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_bool($value)) {
            throw new ObservabilityException(sprintf("Configuration '%s' must be a boolean", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new ObservabilityException(sprintf("Configuration '%s' must be a non-empty string", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function optionalStringOption(array $config, string $key, string $path): ?string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new ObservabilityException(sprintf("Configuration '%s' must be a non-empty string or null", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default, string $path): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value)) {
            throw new ObservabilityException(sprintf("Configuration '%s' must be an integer", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatOption(array $config, string $key, float $default, string $path): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !is_float($value)) {
            throw new ObservabilityException(sprintf("Configuration '%s' must be a number", $path));
        }

        return (float) $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $default
     * @return list<string>
     */
    private static function stringListOption(
        array $config,
        string $key,
        array $default,
        string $path,
    ): array {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if ($value === null && $key !== 'exclude_paths') {
            return $default;
        }

        if (!is_array($value)) {
            throw new ObservabilityException(sprintf("Configuration '%s' must be an array of strings", $path));
        }

        $result = [];

        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new ObservabilityException(sprintf("Configuration '%s' must contain only non-empty strings", $path));
            }

            $result[] = $item;
        }

        return $result;
    }
}
