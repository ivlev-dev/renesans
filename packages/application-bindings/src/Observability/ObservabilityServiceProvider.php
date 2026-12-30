<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability;

use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Bindings\Observability\Internal\AccessLogRegistrar;
use Renesans\Bindings\Observability\Internal\AccessRegistrar;
use Renesans\Bindings\Observability\Internal\ConfigReader;
use Renesans\Bindings\Observability\Internal\HealthRegistrar;
use Renesans\Bindings\Observability\Internal\InstrumentationRegistrar;
use Renesans\Bindings\Observability\Internal\MetricsRegistrar;
use Renesans\Bindings\Observability\Internal\TracingRegistrar;
use Renesans\Observability\Otlp\OtlpSpanExporter;

final class ObservabilityServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        ConfigReader::config($app);

        $container = $app->getContainer();
        $preRegisteredOtlpProcessor = $container->isRegistered(OtlpSpanExporter::class);

        AccessRegistrar::register($app);
        HealthRegistrar::register($app);
        MetricsRegistrar::register($app);
        TracingRegistrar::register($app, $preRegisteredOtlpProcessor);
        AccessLogRegistrar::register($app);
        InstrumentationRegistrar::register($app);
    }

    public function boot(Application $app): void
    {
    }
}
