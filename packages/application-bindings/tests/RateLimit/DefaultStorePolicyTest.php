<?php

declare(strict_types=1);

namespace Renesans\Bindings\Tests\RateLimit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Application\Application;
use Renesans\Bindings\RateLimit\RateLimitServiceProvider;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitStoreInterface;
use Throwable;

final class DefaultStorePolicyTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    /**
     * @var list<Application>
     */
    private array $apps = [];

    protected function tearDown(): void
    {
        foreach ($this->apps as $app) {
            if (!$app->isShutdown()) {
                try {
                    $app->shutdown();
                } catch (Throwable) {
                }
            }
        }

        foreach ($this->paths as $path) {
            @rmdir($path);
        }

        $this->apps = [];
        $this->paths = [];

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config, ?string $environment = 'production'): Application
    {
        $path = sys_get_temp_dir() . '/renesans-bindings-rate-limit-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        $env = $environment === null ? new Env() : new Env(['APP_ENV' => $environment]);
        $app = new Application($path, new Config($config), $env);
        $this->apps[] = $app;

        return $app;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function bootedApp(array $config, ?string $environment = 'production'): Application
    {
        $app = $this->app($config, $environment);
        $app->register(new RateLimitServiceProvider());
        $app->boot();

        return $app;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function assertBootRejected(array $config, string $environment = 'production'): InvalidRateLimitException
    {
        $app = $this->app($config, $environment);
        $app->register(new RateLimitServiceProvider());

        try {
            $app->boot();
            self::fail('Expected InvalidRateLimitException for implicit memory store');
        } catch (InvalidRateLimitException $exception) {
            self::assertStringContainsString('memory', $exception->getMessage());
            self::assertStringContainsString('allow_implicit_memory', $exception->getMessage());
            self::assertFalse($app->getContainer()->isRegistered(RateLimitStoreInterface::class));

            return $exception;
        }
    }

    #[Test]
    public function productionRejectsImplicitMemoryWhenStoreIsMissing(): void
    {
        $this->assertBootRejected([]);
        $this->assertBootRejected(['rate_limit' => []]);
        $this->assertBootRejected(['rate_limits' => []]);
        $this->assertBootRejected(['auth' => ['rate_limits' => []]]);
    }

    #[Test]
    public function productionRejectsImplicitMemoryWhenStoreArrayHasNoDriver(): void
    {
        $this->assertBootRejected(['rate_limit' => ['store' => ['max_keys' => 100]]]);
        $this->assertBootRejected(['rate_limit' => ['store' => ['driver' => null]]]);
        $this->assertBootRejected(['rate_limit' => ['store' => []]]);
    }

    #[Test]
    public function productionAcceptsExplicitMemoryStore(): void
    {
        $stringApp = $this->bootedApp(['rate_limit' => ['store' => 'memory']]);
        self::assertInstanceOf(InMemoryRateLimitStore::class, $stringApp->get(RateLimitStoreInterface::class));

        $aliasApp = $this->bootedApp(['rate_limit' => ['store' => 'in-memory']]);
        self::assertInstanceOf(InMemoryRateLimitStore::class, $aliasApp->get(RateLimitStoreInterface::class));

        $arrayApp = $this->bootedApp(['rate_limit' => ['store' => ['driver' => 'memory']]]);
        self::assertInstanceOf(InMemoryRateLimitStore::class, $arrayApp->get(RateLimitStoreInterface::class));

        $optOutApp = $this->bootedApp([
            'rate_limit' => [
                'store' => 'memory',
                'allow_implicit_memory' => false,
            ],
        ]);
        self::assertInstanceOf(InMemoryRateLimitStore::class, $optOutApp->get(RateLimitStoreInterface::class));
    }

    #[Test]
    public function explicitOptInAllowsImplicitMemoryInProduction(): void
    {
        $app = $this->bootedApp([
            'rate_limit' => [
                'allow_implicit_memory' => true,
            ],
        ]);
        self::assertInstanceOf(InMemoryRateLimitStore::class, $app->get(RateLimitStoreInterface::class));

        $arrayApp = $this->bootedApp([
            'rate_limit' => [
                'allow_implicit_memory' => true,
                'store' => ['max_keys' => 50],
            ],
        ]);
        self::assertInstanceOf(InMemoryRateLimitStore::class, $arrayApp->get(RateLimitStoreInterface::class));
    }

    #[Test]
    public function nonProductionEnvironmentsAllowImplicitMemory(): void
    {
        $developmentApp = $this->bootedApp([], 'development');
        self::assertInstanceOf(InMemoryRateLimitStore::class, $developmentApp->get(RateLimitStoreInterface::class));

        $testingApp = $this->bootedApp(['rate_limit' => ['store' => ['max_keys' => 20]]], 'testing');
        self::assertInstanceOf(InMemoryRateLimitStore::class, $testingApp->get(RateLimitStoreInterface::class));

        $configuredEnvApp = $this->bootedApp(['app' => ['env' => 'development'], 'rate_limit' => []], null);
        self::assertInstanceOf(InMemoryRateLimitStore::class, $configuredEnvApp->get(RateLimitStoreInterface::class));
    }

    #[Test]
    public function explicitOptOutRejectsImplicitMemoryInAnyEnvironment(): void
    {
        $exception = $this->assertBootRejected([
            'rate_limit' => [
                'allow_implicit_memory' => false,
            ],
        ], 'development');
        self::assertStringContainsString('production', $exception->getMessage());
    }

    #[Test]
    public function invalidOptInShapeIsRejected(): void
    {
        foreach ([1, 'true', null, []] as $index => $value) {
            $app = $this->app([
                'rate_limit' => [
                    'allow_implicit_memory' => $value,
                ],
            ], 'development');
            $app->register(new RateLimitServiceProvider());

            try {
                $app->boot();
                self::fail('Expected InvalidRateLimitException for invalid opt-in value #' . $index);
            } catch (InvalidRateLimitException $exception) {
                self::assertStringContainsString('rate_limit.allow_implicit_memory', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function preRegisteredStoreBypassesProductionGuard(): void
    {
        $app = $this->app([], 'production');
        $store = new InMemoryRateLimitStore();
        $app->getContainer()->value(RateLimitStoreInterface::class, $store);
        $app->register(new RateLimitServiceProvider());
        $app->boot();

        self::assertSame($store, $app->get(RateLimitStoreInterface::class));
    }
}
