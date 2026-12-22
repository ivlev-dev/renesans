<?php

declare(strict_types=1);

namespace Renesans\Bindings\Features;

use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Bindings\Features\Internal\AuditFactory;
use Renesans\Bindings\Features\Internal\ConfigReader;
use Renesans\Bindings\Features\Internal\ContainerHelper;
use Renesans\Bindings\Features\Internal\StoreFactory;
use Renesans\Features\FeatureContext;
use Renesans\Features\FeatureException;
use Renesans\Features\FeatureManager;
use Renesans\Features\FeatureStoreInterface;

final class FeaturesServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        ConfigReader::config($app);

        ContainerHelper::registerSingleton(
            $app,
            FeatureStoreInterface::class,
            static function () use ($app): FeatureStoreInterface {
                return StoreFactory::buildStore($app);
            },
        );
        ContainerHelper::registerSingleton($app, FeatureManager::class, static function () use ($app): FeatureManager {
            $config = ConfigReader::config($app);
            $store = ContainerHelper::resolve($app, FeatureStoreInterface::class, FeatureStoreInterface::class);
            $defaultEnabled = ConfigReader::boolOption(
                $config,
                ['default_enabled', 'defaultEnabled'],
                false,
                'features.default_enabled',
            );

            return new FeatureManager($store, $defaultEnabled, AuditFactory::resolveAudit($app, $config));
        });
        ContainerHelper::registerSingleton($app, FeatureContext::class, static function () use ($app): FeatureContext {
            $config = ConfigReader::config($app);
            $context = $config['context'] ?? [];

            if (!is_array($context)) {
                throw new FeatureException("Configuration 'features.context' must be an array");
            }

            /** @var array<string, mixed> $context */
            return new FeatureContext($context);
        });
    }

    public function boot(Application $app): void
    {
    }
}
