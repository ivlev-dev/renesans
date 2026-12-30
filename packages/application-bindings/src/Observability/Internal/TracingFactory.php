<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability\Internal;

use Psr\Http\Client\ClientInterface;
use Renesans\Application\Application;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Otlp\OtlpExporterOptions;
use Renesans\Observability\Otlp\OtlpSpanExporter;
use Renesans\Observability\Tracing\AlwaysOffSampler;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\ClockInterface;
use Renesans\Observability\Tracing\SamplerInterface;
use Renesans\Observability\Tracing\SpanProcessorInterface;
use Renesans\Observability\Tracing\SystemClock;
use Renesans\Observability\Tracing\TraceIdRatioBasedSampler;
use Throwable;

/**
 * @internal
 */
final class TracingFactory
{
    public static function buildOtlpExporterOptions(Application $app): OtlpExporterOptions
    {
        $tracing = ConfigReader::section(ConfigReader::config($app), 'tracing');
        $otlp = ConfigReader::otlpConfig($tracing);
        $serviceName = self::serviceName($app, $tracing);
        $serviceVersion = ConfigReader::optionalStringOption(
            $tracing,
            'service_version',
            "observability.tracing.service_version",
        ) ?? ConfigReader::optionalStringOption($tracing, 'version', "observability.tracing.version");
        $endpoint = ConfigReader::stringOption(
            $otlp,
            'endpoint',
            'http://localhost:4318',
            "observability.tracing.otlp.endpoint",
        );
        $timeout = ConfigReader::floatOption(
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

        $scopeName = ConfigReader::stringOption(
            $otlp,
            'scope_name',
            $serviceName,
            "observability.tracing.otlp.scope_name",
        );
        $scopeVersion = ConfigReader::optionalStringOption(
            $otlp,
            'scope_version',
            "observability.tracing.otlp.scope_version",
        ) ?? $serviceVersion;

        $allowInsecureHttp = ConfigReader::boolOption(
            $otlp,
            'allow_insecure_http',
            false,
            'observability.tracing.otlp.allow_insecure_http',
        );

        try {
            return new OtlpExporterOptions(
                endpoint: $endpoint,
                headers: $headers,
                timeout: $timeout,
                serviceName: $serviceName,
                resourceAttributes: $resourceAttributes,
                scopeName: $scopeName,
                scopeVersion: $scopeVersion,
                allowInsecureHttp: $allowInsecureHttp,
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
     * @param array<string, mixed> $tracing
     */
    public static function resolveSampler(Application $app, array $tracing): SamplerInterface
    {
        $container = $app->getContainer();

        if ($container->isRegistered(SamplerInterface::class)) {
            return ContainerHelper::resolve($app, SamplerInterface::class, SamplerInterface::class);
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

    /**
     * @param array<string, mixed> $tracing
     */
    public static function resolveClock(Application $app, array $tracing): ClockInterface
    {
        $clock = $tracing['clock'] ?? null;

        if ($clock instanceof ClockInterface) {
            return $clock;
        }

        if (is_string($clock) && trim($clock) !== '') {
            return ContainerHelper::resolve($app, trim($clock), ClockInterface::class);
        }

        if ($clock !== null) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.clock' must be a ClockInterface instance or service id",
            );
        }

        $container = $app->getContainer();

        if ($container->isRegistered(ClockInterface::class)) {
            return ContainerHelper::resolve($app, ClockInterface::class, ClockInterface::class);
        }

        return new SystemClock();
    }

    /**
     * @param array<string, mixed> $tracing
     * @return list<SpanProcessorInterface>
     */
    public static function resolveProcessors(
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
                    $processors[] = ContainerHelper::resolve($app, trim($processor), SpanProcessorInterface::class);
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
            is_array($otlp) => ConfigReader::boolOption(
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
            $processors[] = ContainerHelper::resolve($app, OtlpSpanExporter::class, OtlpSpanExporter::class);
        }

        return $processors;
    }

    /**
     * @param array<string, mixed> $otlp
     */
    public static function resolveOtlpClient(Application $app, array $otlp): ?ClientInterface
    {
        $client = $otlp['client'] ?? null;

        if ($client instanceof ClientInterface) {
            return $client;
        }

        if (is_string($client) && trim($client) !== '') {
            return ContainerHelper::resolve($app, trim($client), ClientInterface::class);
        }

        if ($client !== null) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.otlp.client' must be a ClientInterface instance or service id",
            );
        }

        $container = $app->getContainer();

        if ($container->isRegistered(ClientInterface::class)) {
            return ContainerHelper::resolve($app, ClientInterface::class, ClientInterface::class);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $tracing
     */
    public static function serviceName(Application $app, array $tracing): string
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
}
