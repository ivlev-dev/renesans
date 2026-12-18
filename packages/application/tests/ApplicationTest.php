<?php

declare(strict_types=1);

namespace Renesans\Application\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerInterface;
use Renesans\Application\Application;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Application\Tests\Fixtures\BootThrowingProvider;
use Renesans\Application\Tests\Fixtures\FirstProvider;
use Renesans\Application\Tests\Fixtures\NotAProvider;
use Renesans\Application\Tests\Fixtures\SecondProvider;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\DI\Container;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use RuntimeException;

final class ApplicationTest extends TestCase
{
    protected function setUp(): void
    {
        FirstProvider::$events = [];
        SecondProvider::$events = [];
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();
        parent::tearDown();
    }

    #[Test]
    public function itCreatesApplicationAndNormalizesBasePath(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir . '/');

        self::assertSame($dir, $app->basePath());
        self::assertSame($dir . '/config/app.php', $app->basePath('config/app.php'));
        self::assertSame($dir . '/config/app.php', $app->basePath('/config/app.php'));
        self::assertInstanceOf(Container::class, $app->getContainer());
        self::assertInstanceOf(Config::class, $app->getConfig());
        self::assertInstanceOf(Env::class, $app->getEnv());
        self::assertInstanceOf(EventLoop::class, $app->getLoop());
        self::assertFalse($app->isBooted());
        self::assertFalse($app->isShutdown());
    }

    #[Test]
    public function itCreatesApplicationViaFactory(): void
    {
        $dir = $this->makeTempDirectory();
        $app = Application::create($dir);

        self::assertInstanceOf(Application::class, $app);
        self::assertSame($dir, $app->basePath());
    }

    #[Test]
    public function itRegistersCoreValuesAndPsrContainerAlias(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);

        self::assertSame($app, $app->get(Application::class));
        self::assertSame($app->getConfig(), $app->get(Config::class));
        self::assertSame($app->getEnv(), $app->get(Env::class));
        self::assertSame($app->getContainer(), $app->get(Container::class));
        self::assertSame($app->getLoop(), $app->get(EventLoop::class));
        self::assertSame($app->getContainer(), $app->get(ContainerInterface::class));
        self::assertTrue($app->has(ContainerInterface::class));
        self::assertTrue($app->has(Application::class));
    }

    #[Test]
    public function itUsesProvidedDependencies(): void
    {
        $dir = $this->makeTempDirectory();
        $config = new Config(['app' => ['env' => 'testing']]);
        $env = new Env(['APP_ENV' => 'development']);
        $loop = new EventLoop();
        $container = new Container(null, $loop);
        $app = new Application($dir, $config, $env, $container, $loop);

        self::assertSame($config, $app->getConfig());
        self::assertSame($env, $app->getEnv());
        self::assertSame($container, $app->getContainer());
        self::assertSame($loop, $app->getLoop());
        self::assertSame($container, $app->get(Container::class));
    }

    #[Test]
    public function itLoadsEnvFileAndConfigDirectory(): void
    {
        $dir = $this->makeTempDirectory();
        file_put_contents($dir . '/.env', "APP_ENV=testing\nCUSTOM_VALUE=hello\n");
        mkdir($dir . '/config');
        file_put_contents(
            $dir . '/config/app.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ['env' => 'from-config', 'name' => 'demo'];\n",
        );
        file_put_contents(
            $dir . '/config/database.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ['driver' => 'sqlite'];\n",
        );

        $app = new Application($dir, null, new Env());

        self::assertSame('testing', $app->env('APP_ENV'));
        self::assertSame('hello', $app->env('CUSTOM_VALUE'));
        self::assertNull($app->env('MISSING'));
        self::assertSame('fallback', $app->env('MISSING', 'fallback'));
        self::assertSame('from-config', $app->config('app.env'));
        self::assertSame('demo', $app->config('app.name'));
        self::assertSame('sqlite', $app->config('database.driver'));
        self::assertSame('testing', $app->environment());
        self::assertTrue($app->isTesting());
        self::assertFalse($app->isProduction());
        self::assertFalse($app->isDevelopment());
    }

    #[Test]
    public function itSupportsEnvironmentHelpers(): void
    {
        $dir = $this->makeTempDirectory();
        $production = new Application($dir, new Config(['app' => ['env' => 'production']]), new Env());
        self::assertSame('production', $production->environment());
        self::assertTrue($production->isProduction());

        $development = new Application(
            $dir,
            new Config(['app' => ['env' => 'development']]),
            new Env(['APP_ENV' => 'development']),
        );
        self::assertSame('development', $development->environment());
        self::assertTrue($development->isDevelopment());

        $testing = new Application($dir, new Config(), new Env(['APP_ENV' => 'testing']));
        self::assertSame('testing', $testing->environment());
        self::assertTrue($testing->isTesting());

        $default = new Application($dir, new Config(), new Env());
        self::assertSame('production', $default->environment());
    }

    #[Test]
    public function itRegistersAndBootsProvidersInOrder(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);

        $first = new FirstProvider();
        $second = new SecondProvider();
        $app->register($first)->register($second);

        self::assertSame([$first, $second], $app->providers());
        self::assertSame([], FirstProvider::$events);
        self::assertSame([], SecondProvider::$events);

        $app->boot();

        self::assertTrue($app->isBooted());
        self::assertSame(['first:register', 'first:boot'], FirstProvider::$events);
        self::assertSame(['second:register', 'second:boot'], SecondProvider::$events);
    }

    #[Test]
    public function itIgnoresDuplicateProviders(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);

        $provider = new FirstProvider();
        $app->register($provider)->register($provider)->register(FirstProvider::class);

        self::assertCount(1, $app->providers());
    }

    #[Test]
    public function itResolvesStringProvidersFromContainer(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);
        $provider = new SecondProvider();
        $app->getContainer()->value(SecondProvider::class, $provider);
        $app->getContainer()->value('provider.service', $provider);

        $app->register(SecondProvider::class)->register('provider.service');
        self::assertSame([$provider], $app->providers());
    }

    #[Test]
    public function itRejectsInvalidStringProvider(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);
        $app->getContainer()->value('not.a.provider', new NotAProvider());

        $this->expectException(ApplicationException::class);
        $app->register('not.a.provider');
    }

    #[Test]
    public function itRejectsUnknownStringProvider(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);

        $this->expectException(ApplicationException::class);
        $app->register('missing.provider');
    }

    #[Test]
    public function itRegistersConfiguredProviders(): void
    {
        $dir = $this->makeTempDirectory();
        $config = new Config([
            'app' => [
                'providers' => [FirstProvider::class, SecondProvider::class],
            ],
        ]);
        $app = new Application($dir, $config);
        $app->boot();

        self::assertTrue($app->isBooted());
        self::assertCount(2, $app->providers());
        self::assertInstanceOf(FirstProvider::class, $app->providers()[0]);
        self::assertInstanceOf(SecondProvider::class, $app->providers()[1]);
        self::assertSame(['second:register', 'second:boot'], SecondProvider::$events);
    }

    #[Test]
    public function itRejectsNonArrayConfiguredProviders(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir, new Config(['app' => ['providers' => 'invalid']]));

        $this->expectException(ApplicationException::class);
        $app->registerConfiguredProviders();
    }

    #[Test]
    public function itRejectsRegistrationAfterBoot(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);
        $app->boot();

        $this->expectException(ApplicationException::class);
        $app->register(new FirstProvider());
    }

    #[Test]
    public function itDoesNotMarkBootedWhenBootFails(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);
        $app->register(new BootThrowingProvider());

        try {
            $app->boot();
            self::fail('Expected boot failure');
        } catch (ApplicationException $error) {
            self::assertSame('boot failed', $error->getMessage());
        }

        self::assertFalse($app->isBooted());
    }

    #[Test]
    public function itBootsIdempotently(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);
        $app->register(new FirstProvider());

        $app->boot();
        $app->boot();

        self::assertSame(['first:register', 'first:boot'], FirstProvider::$events);
    }

    #[Test]
    public function itRunsShutdownCallbacksInReverseOrder(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);
        $order = [];

        $app->onShutdown(static function () use (&$order): void {
            $order[] = 'first';
        });
        $app->onShutdown(static function () use (&$order): void {
            $order[] = 'second';
        });
        $app->onShutdown(static function () use (&$order): void {
            $order[] = 'third';
        });

        $app->shutdown();

        self::assertSame(['third', 'second', 'first'], $order);
        self::assertTrue($app->isShutdown());
    }

    #[Test]
    public function itContinuesShutdownAfterErrorsAndThrowsFirst(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);
        $order = [];

        $app->onShutdown(static function () use (&$order): void {
            $order[] = 'first';
        });
        $app->onShutdown(static function () use (&$order): void {
            $order[] = 'second-error';
            throw new RuntimeException('second failed');
        });
        $app->onShutdown(static function () use (&$order): void {
            $order[] = 'third-error';
            throw new RuntimeException('third failed');
        });

        try {
            $app->shutdown();
            self::fail('Expected shutdown failure');
        } catch (RuntimeException $error) {
            self::assertSame('third failed', $error->getMessage());
        }

        self::assertSame(['third-error', 'second-error', 'first'], $order);
        self::assertTrue($app->isShutdown());
    }

    #[Test]
    public function itShutsDownIdempotently(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);
        $calls = 0;

        $app->onShutdown(static function () use (&$calls): void {
            $calls++;
        });

        $app->shutdown();
        $app->shutdown();

        self::assertSame(1, $calls);
    }

    #[Test]
    public function itShutsDownEvenWhenNotBooted(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir);
        $called = false;

        $app->onShutdown(static function () use (&$called): void {
            $called = true;
        });

        $app->shutdown();

        self::assertTrue($called);
        self::assertTrue($app->isShutdown());
        self::assertFalse($app->isBooted());
    }
}
