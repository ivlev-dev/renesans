<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Features\ArrayFeatureStore;
use Renesans\Features\FeatureContext;
use Renesans\Features\FeatureException;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;
use Renesans\Features\FeatureStoreInterface;
use Renesans\Bindings\Features\FeaturesServiceProvider;
use Renesans\Features\InMemoryFeatureStore;
use Renesans\Features\JsonFileFeatureStore;
use stdClass;
use Throwable;

final class FeaturesServiceProviderTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $this->removePath($path);
        }

        $this->paths = [];
    }

    private function removePath(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $this->removePath($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-features-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config = []): Application
    {
        $app = new Application($this->tempDirectory(), new Config($config), new Env());
        $app->register(new FeaturesServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function registersDefaultsWithoutConfiguration(): void
    {
        $app = $this->app();

        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        self::assertSame($manager, $app->get(FeatureManager::class));
        self::assertInstanceOf(ArrayFeatureStore::class, $manager->store());
        self::assertSame($manager->store(), $app->get(FeatureStoreInterface::class));
        self::assertSame([], $manager->store()->all());
        self::assertFalse($manager->isEnabled('unknown'));
        self::assertSame('default', $manager->variant('unknown'));

        $context = $app->get(FeatureContext::class);
        self::assertInstanceOf(FeatureContext::class, $context);
        self::assertSame($context, $app->get(FeatureContext::class));
        self::assertSame([], $context->all());
        self::assertNull($context->bucketKey());

        $app->shutdown();
    }

    #[Test]
    public function registersConfiguredFlagsDefaultEnabledAndContext(): void
    {
        $objectFlag = new FeatureFlag('object', true);
        $app = $this->app([
            'features' => [
                'default_enabled' => true,
                'context' => [
                    'id' => 'user-42',
                    'tenant' => 'acme',
                ],
                'flags' => [
                    'bool_on' => true,
                    'bool_off' => false,
                    'rollout' => 25,
                    'config' => [
                        'description' => 'Configured',
                        'rolloutPercentage' => 50,
                        'variants' => ['a' => 100],
                        'allowList' => ['alice'],
                        'denyList' => ['bob'],
                    ],
                    'object' => $objectFlag,
                ],
            ],
        ]);

        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        $store = $manager->store();
        self::assertInstanceOf(ArrayFeatureStore::class, $store);
        self::assertSame($store, $app->get(FeatureStoreInterface::class));

        self::assertTrue($manager->isEnabled('unknown'));
        self::assertTrue($manager->isEnabled('bool_on', ['id' => 'u1']));
        self::assertFalse($manager->isEnabled('bool_off', ['id' => 'u1']));
        self::assertSame(25, $manager->get('rollout')?->rolloutPercentage);
        self::assertTrue($manager->isEnabled('config', ['id' => 'alice']));
        self::assertFalse($manager->isEnabled('config', ['id' => 'bob']));
        self::assertSame('a', $manager->variant('config', ['id' => 'alice']));
        self::assertSame($objectFlag, $manager->get('object'));
        self::assertSame('Configured', $manager->get('config')?->description);

        $context = $app->get(FeatureContext::class);
        self::assertInstanceOf(FeatureContext::class, $context);
        self::assertSame('user-42', $context->bucketKey());
        self::assertSame(['user-42', 'acme'], $context->identities());
        self::assertSame(['id' => 'user-42', 'tenant' => 'acme'], $context->all());

        $app->shutdown();
    }

    #[Test]
    public function supportsMemoryAndJsonFileStores(): void
    {
        $app = $this->app([
            'features' => [
                'store' => 'memory',
                'flags' => ['flag' => true],
            ],
        ]);
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        self::assertInstanceOf(InMemoryFeatureStore::class, $manager->store());
        self::assertTrue($manager->isEnabled('flag'));
        $manager->define(new FeatureFlag('added', true));
        self::assertTrue($manager->isEnabled('added'));
        $app->shutdown();

        $app = $this->app([
            'features' => [
                'store' => [
                    'driver' => 'in_memory',
                    'flags' => ['flag' => 100],
                ],
            ],
        ]);
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        self::assertInstanceOf(InMemoryFeatureStore::class, $manager->store());
        self::assertSame(100, $manager->get('flag')?->rolloutPercentage);
        $app->shutdown();

        $base = $this->tempDirectory();
        mkdir($base . '/storage', 0777, true);
        $logger = new NullLogger();
        $app = new Application($base, new Config([
            'features' => [
                'store' => [
                    'driver' => 'json_file',
                    'path' => 'storage/flags.json',
                    'logger' => $logger,
                ],
            ],
        ]), new Env());
        $app->register(new FeaturesServiceProvider());
        $app->boot();
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        $store = $manager->store();
        self::assertInstanceOf(JsonFileFeatureStore::class, $store);
        self::assertSame($store, $app->get(FeatureStoreInterface::class));
        self::assertSame([], $store->all());
        $manager->define(new FeatureFlag('persisted', true, 'Saved', 10, ['a' => 100], ['alice'], ['bob']));

        $reloaded = new JsonFileFeatureStore($base . '/storage/flags.json');
        $flag = $reloaded->get('persisted');
        self::assertNotNull($flag);
        self::assertSame('Saved', $flag->description);
        self::assertSame(10, $flag->rolloutPercentage);
        self::assertSame(['a' => 100], $flag->variants);
        self::assertSame(['alice'], $flag->allowList);
        self::assertSame(['bob'], $flag->denyList);
        $app->shutdown();

        $absolutePath = $this->tempDirectory() . '/flags.json';
        $app = $this->app([
            'features' => [
                'store' => 'json_file',
                'path' => $absolutePath,
            ],
        ]);
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        self::assertInstanceOf(JsonFileFeatureStore::class, $manager->store());
        $manager->define(new FeatureFlag('absolute', true));
        self::assertTrue((new JsonFileFeatureStore($absolutePath))->get('absolute') !== null);
        $app->shutdown();
    }

    #[Test]
    public function supportsCustomStoreInstancesServicesAndContainerOverrides(): void
    {
        $customStore = new InMemoryFeatureStore(['custom' => new FeatureFlag('custom', true)]);
        $app = $this->app([
            'features' => [
                'store' => $customStore,
                'flags' => ['ignored' => true],
            ],
        ]);
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        self::assertSame($customStore, $manager->store());
        self::assertTrue($manager->isEnabled('custom'));
        self::assertFalse($manager->isEnabled('ignored'));
        $app->shutdown();

        $serviceStore = new InMemoryFeatureStore(['service' => new FeatureFlag('service', true)]);
        $base = $this->tempDirectory();
        $app = new Application($base, new Config([
            'features' => [
                'store' => 'app.feature_store',
            ],
        ]), new Env());
        $app->getContainer()->value('app.feature_store', $serviceStore);
        $app->register(new FeaturesServiceProvider());
        $app->boot();
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        self::assertSame($serviceStore, $manager->store());
        self::assertTrue($manager->isEnabled('service'));
        $app->shutdown();

        $driverStore = new InMemoryFeatureStore(['driver' => new FeatureFlag('driver', true)]);
        $base = $this->tempDirectory();
        $app = new Application($base, new Config([
            'features' => [
                'store' => [
                    'driver' => 'service',
                    'id' => 'app.driver_store',
                ],
            ],
        ]), new Env());
        $app->getContainer()->value('app.driver_store', $driverStore);
        $app->register(new FeaturesServiceProvider());
        $app->boot();
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        self::assertSame($driverStore, $manager->store());
        $app->shutdown();

        $overrideStore = new InMemoryFeatureStore(['override' => new FeatureFlag('override', true)]);
        $overrideContext = new FeatureContext(['id' => 'override']);
        $base = $this->tempDirectory();
        $app = new Application($base, new Config([
            'features' => [
                'store' => 'array',
                'flags' => ['ignored' => true],
                'default_enabled' => true,
                'context' => ['id' => 'ignored'],
            ],
        ]), new Env());
        $container = $app->getContainer();
        $container->value(FeatureStoreInterface::class, $overrideStore);
        $container->value(FeatureContext::class, $overrideContext);
        $app->register(new FeaturesServiceProvider());
        $app->boot();
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        self::assertSame($overrideStore, $manager->store());
        self::assertTrue($manager->isEnabled('override'));
        self::assertNull($manager->get('ignored'));
        self::assertSame($overrideContext, $app->get(FeatureContext::class));
        $app->shutdown();
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $cases = [
            ['features' => 'invalid'],
            ['features' => ['store' => 123]],
            ['features' => ['store' => '']],
            ['features' => ['store' => 'unknown']],
            ['features' => ['store' => ['driver' => 123]]],
            ['features' => ['store' => ['driver' => '']]],
            ['features' => ['store' => ['driver' => 'unknown']]],
            ['features' => ['store' => ['driver' => 'service']]],
            ['features' => ['store' => ['driver' => 'service', 'id' => '']]],
            ['features' => ['store' => ['driver' => 'service', 'id' => 'missing.store']]],
            ['features' => ['store' => ['driver' => 'custom', 'service' => 123]]],
            ['features' => ['store' => ['driver' => 'json_file']]],
            ['features' => ['store' => ['driver' => 'json_file', 'path' => 123]]],
            ['features' => ['store' => ['driver' => 'json_file', 'path' => '']]],
            ['features' => ['store' => ['driver' => 'json_file', 'path' => 'flags.json', 'logger' => 123]]],
            ['features' => ['store' => ['driver' => 'json_file', 'path' => 'flags.json', 'logger' => 'missing.logger']]],
            ['features' => ['flags' => 'invalid']],
            ['features' => ['flags' => [true]]],
            ['features' => ['flags' => ['bad' => new stdClass()]]],
            ['features' => ['flags' => ['bad' => 'string']]],
            ['features' => ['default_enabled' => 'yes']],
            ['features' => ['defaultEnabled' => 1]],
            ['features' => ['context' => 'invalid']],
        ];

        foreach ($cases as $config) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new FeaturesServiceProvider());

            try {
                $app->boot();
                $app->get(FeatureManager::class);
                $app->get(FeatureContext::class);
                self::fail('Expected FeatureException for config: ' . json_encode($config));
            } catch (FeatureException) {
                self::addToAssertionCount(1);
            } finally {
                if (!$app->isShutdown()) {
                    try {
                        $app->shutdown();
                    } catch (Throwable) {
                    }
                }
            }
        }
    }
}
