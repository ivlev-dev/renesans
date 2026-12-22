<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability\Internal;

use Renesans\Application\Application;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Otlp\OtlpExporter;
use Renesans\Observability\Otlp\OtlpExporterOptions;
use Renesans\Observability\Otlp\OtlpSpanExporter;
use Renesans\Observability\Tracing\TraceContextPropagator;
use Renesans\Observability\Tracing\Tracer;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Observability\Tracing\TracingMiddleware;
use Throwable;

/**
 * @internal
 */
final class TracingRegistrar
{
    public static function register(Application $app, bool $preRegisteredOtlpProcessor): void
    {
        ContainerHelper::registerSingleton(
            $app,
            TraceContextPropagator::class,
            static fn (): TraceContextPropagator => new TraceContextPropagator(),
        );
        ContainerHelper::registerSingleton(
            $app,
            OtlpExporterOptions::class,
            static function () use ($app): OtlpExporterOptions {
                return TracingFactory::buildOtlpExporterOptions($app);
            },
        );
        ContainerHelper::registerSingleton($app, OtlpExporter::class, static function () use ($app): OtlpExporter {
            $tracing = ConfigReader::section(ConfigReader::config($app), 'tracing');
            $otlp = ConfigReader::otlpConfig($tracing);
            $options = ContainerHelper::resolve($app, OtlpExporterOptions::class, OtlpExporterOptions::class);
            $client = TracingFactory::resolveOtlpClient($app, $otlp);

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
        ContainerHelper::registerSingleton($app, OtlpSpanExporter::class, static function () use ($app): OtlpSpanExporter {
            $tracing = ConfigReader::section(ConfigReader::config($app), 'tracing');
            $otlp = ConfigReader::otlpConfig($tracing);
            $exporter = ContainerHelper::resolve($app, OtlpExporter::class, OtlpExporter::class);
            $batchSize = ConfigReader::intOption(
                $otlp,
                'batch_size',
                64,
                "observability.tracing.otlp.batch_size",
            );
            $maxQueueSize = ConfigReader::intOption(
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
        ContainerHelper::registerSingleton(
            $app,
            TracerProvider::class,
            static function () use ($app, $preRegisteredOtlpProcessor): TracerProvider {
                $tracing = ConfigReader::section(ConfigReader::config($app), 'tracing');
                $sampler = TracingFactory::resolveSampler($app, $tracing);
                $clock = TracingFactory::resolveClock($app, $tracing);
                $processors = TracingFactory::resolveProcessors($app, $tracing, $preRegisteredOtlpProcessor);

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
        ContainerHelper::registerSingleton($app, Tracer::class, static function () use ($app): Tracer {
            $tracing = ConfigReader::section(ConfigReader::config($app), 'tracing');
            $provider = ContainerHelper::resolve($app, TracerProvider::class, TracerProvider::class);

            return $provider->getTracer(
                TracingFactory::serviceName($app, $tracing),
                ConfigReader::optionalStringOption($tracing, 'service_version', "observability.tracing.service_version")
                    ?? ConfigReader::optionalStringOption($tracing, 'version', "observability.tracing.version"),
            );
        });
        ContainerHelper::registerSingleton($app, TracingMiddleware::class, static function () use ($app): TracingMiddleware {
            $tracing = ConfigReader::section(ConfigReader::config($app), 'tracing');
            $tracer = ContainerHelper::resolve($app, Tracer::class, Tracer::class);
            $propagator = ContainerHelper::resolve($app, TraceContextPropagator::class, TraceContextPropagator::class);
            $injectResponseHeader = ConfigReader::boolOption(
                $tracing,
                'inject_response_header',
                true,
                "observability.tracing.inject_response_header",
            );

            return new TracingMiddleware($tracer, $propagator, $injectResponseHeader);
        });
    }
}
