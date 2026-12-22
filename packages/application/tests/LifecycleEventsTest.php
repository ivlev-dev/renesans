<?php

declare(strict_types=1);

namespace Renesans\Application\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Renesans\Application\AbstractServiceProvider;
use Renesans\Application\Application;
use Renesans\Application\Events\ApplicationBooted;
use Renesans\Application\Events\ApplicationBooting;
use Renesans\Application\Events\ApplicationEvent;
use Renesans\Application\Events\ApplicationShutdown;
use Renesans\Application\Events\ApplicationShuttingDown;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\EventLoop\Loop;
use Renesans\Events\EventDispatcher;
use Renesans\Bindings\Events\EventServiceProvider;
use RuntimeException;

final class LifecycleEventsTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();
        parent::tearDown();
    }

    #[Test]
    public function publishesApplicationLifecycleEventsInOrderWithApplicationAccess(): void
    {
        $log = new LifecycleLog();
        $dispatcher = new EventDispatcher();

        $provider = new class ($log) extends AbstractServiceProvider {
            public function __construct(private readonly LifecycleLog $log)
            {
            }

            public function register(Application $app): void
            {
                $this->log->entries[] = 'provider:register';
            }

            public function boot(Application $app): void
            {
                $this->log->entries[] = 'provider:boot';
            }
        };

        $app = new Application($this->makeTempDirectory(), new Config([]), new Env());
        $app->getContainer()->value(EventDispatcherInterface::class, $dispatcher);
        $app->register($provider);

        $dispatcher->listen(ApplicationBooting::class, static function (ApplicationEvent $event) use ($log, $app): void {
            self::assertSame($app, $event->getApplication());
            self::assertFalse($app->isBooted());
            $log->entries[] = 'booting';
        });
        $dispatcher->listen(ApplicationBooted::class, static function (ApplicationEvent $event) use ($log, $app): void {
            self::assertSame($app, $event->getApplication());
            self::assertTrue($app->isBooted());
            $log->entries[] = 'booted';
        });
        $dispatcher->listen(ApplicationShuttingDown::class, static function (ApplicationEvent $event) use ($log, $app): void {
            self::assertSame($app, $event->getApplication());
            self::assertTrue($app->isShutdown());
            $log->entries[] = 'shutting_down';
        });
        $dispatcher->listen(ApplicationShutdown::class, static function (ApplicationEvent $event) use ($log, $app): void {
            self::assertSame($app, $event->getApplication());
            self::assertTrue($app->isShutdown());
            $log->entries[] = 'shutdown';
        });
        $app->onShutdown(static function () use ($log): void {
            $log->entries[] = 'shutdown-callback';
        });

        $app->boot();
        $app->boot();
        $app->shutdown();
        $app->shutdown();

        self::assertSame(
            [
                'provider:register',
                'booting',
                'provider:boot',
                'booted',
                'shutting_down',
                'shutdown-callback',
                'shutdown',
            ],
            $log->entries,
        );
    }

    #[Test]
    public function worksWithoutEventDispatcherAndWithoutEventsPackageService(): void
    {
        $app = new Application($this->makeTempDirectory(), new Config([]), new Env());
        $called = false;
        $app->onShutdown(static function () use (&$called): void {
            $called = true;
        });

        $app->boot();
        self::assertTrue($app->isBooted());
        $app->shutdown();

        self::assertTrue($called);
        self::assertTrue($app->isShutdown());
    }

    #[Test]
    public function rejectsInvalidEventDispatcherService(): void
    {
        $app = new Application($this->makeTempDirectory(), new Config([]), new Env());
        $app->getContainer()->value(EventDispatcherInterface::class, new \stdClass());

        $this->expectException(ApplicationException::class);
        $app->boot();
    }

    #[Test]
    public function shutdownListenerErrorsDoNotPreventCallbacksAndRemainingEvents(): void
    {
        $app = new Application($this->makeTempDirectory(), new Config([]), new Env());
        $dispatcher = new EventDispatcher();
        $app->getContainer()->value(EventDispatcherInterface::class, $dispatcher);
        $order = [];

        $dispatcher->listen(ApplicationShuttingDown::class, static function () use (&$order): void {
            $order[] = 'shutting_down-error';
            throw new RuntimeException('listener failed');
        });
        $dispatcher->listen(ApplicationShutdown::class, static function () use (&$order): void {
            $order[] = 'shutdown';
        });
        $app->onShutdown(static function () use (&$order): void {
            $order[] = 'callback';
        });

        $app->boot();

        try {
            $app->shutdown();
            self::fail('Expected shutdown listener exception');
        } catch (RuntimeException $error) {
            self::assertSame('listener failed', $error->getMessage());
        }

        self::assertSame(['shutting_down-error', 'callback', 'shutdown'], $order);
        self::assertTrue($app->isShutdown());
    }

    #[Test]
    public function bootFailureDoesNotPublishBootedEvent(): void
    {
        $app = new Application($this->makeTempDirectory(), new Config([]), new Env());
        $dispatcher = new EventDispatcher();
        $app->getContainer()->value(EventDispatcherInterface::class, $dispatcher);
        $events = [];

        $dispatcher->listen(ApplicationBooting::class, static function () use (&$events): void {
            $events[] = 'booting';
        });
        $dispatcher->listen(ApplicationBooted::class, static function () use (&$events): void {
            $events[] = 'booted';
        });
        $app->register(new class () extends AbstractServiceProvider {
            public function boot(Application $app): void
            {
                throw new RuntimeException('boot failed');
            }
        });

        try {
            $app->boot();
            self::fail('Expected boot failure');
        } catch (RuntimeException $error) {
            self::assertSame('boot failed', $error->getMessage());
        }

        self::assertFalse($app->isBooted());
        self::assertSame(['booting'], $events);
    }

    #[Test]
    public function eventServiceProviderConnectsConfiguredLifecycleListeners(): void
    {
        $calls = [];
        $config = new Config([
            'app' => [
                'providers' => [EventServiceProvider::class],
            ],
            'events' => [
                'listeners' => [
                    ApplicationBooting::class => static function (ApplicationBooting $event) use (&$calls): void {
                        $calls[] = $event->name();
                    },
                    ApplicationBooted::class => static function (ApplicationBooted $event) use (&$calls): void {
                        $calls[] = $event->name();
                    },
                    ApplicationShuttingDown::class => static function (ApplicationShuttingDown $event) use (&$calls): void {
                        $calls[] = $event->name();
                    },
                    ApplicationShutdown::class => static function (ApplicationShutdown $event) use (&$calls): void {
                        $calls[] = $event->name();
                    },
                ],
            ],
        ]);
        $app = new Application($this->makeTempDirectory(), $config, new Env());

        $app->boot();
        $app->shutdown();

        self::assertSame(
            [
                'application.booting',
                'application.booted',
                'application.shutting_down',
                'application.shutdown',
            ],
            $calls,
        );
    }
}

final class LifecycleLog
{
    /** @var list<string> */
    public array $entries = [];
}
