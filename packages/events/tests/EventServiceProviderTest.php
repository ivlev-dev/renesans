<?php

declare(strict_types=1);

namespace Renesans\Events\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface as PsrListenerProviderInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Events\EventDispatcher;
use Renesans\Events\EventDispatcherInterface;
use Renesans\Bindings\Events\EventServiceProvider;
use Renesans\Events\EventSubscriberInterface;
use Renesans\Events\Exception\EventDispatcherException;
use Renesans\Events\Exception\InvalidListenerException;
use Renesans\Events\ListenerProviderInterface;
use Renesans\Events\NamedEvent;

final class EventServiceProviderTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        ProviderRecorder::$calls = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $this->removePath($path);
        }

        $this->paths = [];
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-events-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    private function removePath(string $path): void
    {
        if (is_file($path) || is_link($path)) {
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

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config = []): Application
    {
        return new Application($this->tempDirectory(), new Config($config), new Env());
    }

    #[Test]
    public function registersEventDispatcherAndAliasesUnderPsr14Interfaces(): void
    {
        $app = $this->app();
        $app->register(new EventServiceProvider());
        $app->boot();

        $dispatcher = $app->get(EventDispatcher::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
        self::assertSame($dispatcher, $app->get(EventDispatcherInterface::class));
        self::assertSame($dispatcher, $app->get(ListenerProviderInterface::class));
        self::assertSame($dispatcher, $app->get(PsrEventDispatcherInterface::class));
        self::assertSame($dispatcher, $app->get(PsrListenerProviderInterface::class));
    }

    #[Test]
    public function registersConfiguredListenersAndSubscribers(): void
    {
        $app = $this->app([
            'events' => [
                'listeners' => [
                    'demo.event' => [
                        static function (NamedEvent $event): void {
                            ProviderRecorder::$calls[] = 'closure-low:' . $event->get('n');
                        },
                        [
                            static function (NamedEvent $event): void {
                                ProviderRecorder::$calls[] = 'closure-high:' . $event->get('n');
                            },
                            10,
                        ],
                    ],
                    'service.event' => ['app.listener', 5],
                    'class.event' => ConfigListenerFixture::class,
                ],
                'subscribers' => [
                    ConfiguredSubscriber::class,
                    'app.subscriber',
                ],
            ],
        ]);
        $app->getContainer()->value(
            'app.listener',
            static function (NamedEvent $event): void {
                ProviderRecorder::$calls[] = 'service:' . $event->get('n');
            },
        );
        $app->getContainer()->value('app.subscriber', new ServiceSubscriber());
        $app->register(new EventServiceProvider());
        $app->boot();

        $dispatcher = $app->get(PsrEventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
        $dispatcher->dispatch(new NamedEvent('demo.event', ['n' => 1]));
        $dispatcher->dispatch(new NamedEvent('service.event', ['n' => 2]));
        $dispatcher->dispatch(new NamedEvent('class.event', ['n' => 3]));
        $dispatcher->dispatch(new NamedEvent('sub.class', ['n' => 4]));
        $dispatcher->dispatch(new NamedEvent('sub.service', ['n' => 5]));

        self::assertSame(
            [
                'closure-high:1',
                'closure-low:1',
                'service:2',
                'class:3',
                'sub-class:4',
                'sub-service:5',
            ],
            ProviderRecorder::$calls,
        );
    }

    #[Test]
    public function configuredListenersAreActiveImmediatelyAfterRegisterWithoutBoot(): void
    {
        $app = $this->app([
            'events' => [
                'listeners' => [
                    'early.event' => static function (NamedEvent $event): void {
                        ProviderRecorder::$calls[] = 'early:' . $event->get('n');
                    },
                ],
            ],
        ]);
        (new EventServiceProvider())->register($app);

        $dispatcher = $app->get(PsrEventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
        $dispatcher->dispatch(new NamedEvent('early.event', ['n' => 7]));

        self::assertSame(['early:7'], ProviderRecorder::$calls);
    }

    #[Test]
    public function subscribesContainerServicesAndClassesAtBootIdempotently(): void
    {
        $app = $this->app([
            'events' => [
                'subscribers' => [
                    'app.subscriber',
                    ConfiguredSubscriber::class,
                ],
            ],
        ]);
        $app->getContainer()->value('app.subscriber', new ServiceSubscriber());
        $provider = new EventServiceProvider();
        $app->register($provider);
        $app->boot();
        $provider->boot($app);
        $provider->boot($app);

        $dispatcher = $app->get(EventDispatcher::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
        $dispatcher->dispatch(new NamedEvent('sub.service', ['n' => 8]));
        $dispatcher->dispatch(new NamedEvent('sub.class', ['n' => 9]));

        self::assertSame(['sub-service:8', 'sub-class:9'], ProviderRecorder::$calls);
    }

    #[Test]
    public function configuredServiceListenerResolvesLazilyAtDispatch(): void
    {
        $app = $this->app([
            'events' => [
                'listeners' => [
                    'late.event' => 'late.listener',
                ],
            ],
        ]);
        $app->register(new EventServiceProvider());
        $app->boot();
        $app->getContainer()->value(
            'late.listener',
            static function (NamedEvent $event): void {
                ProviderRecorder::$calls[] = 'late:' . $event->get('n');
            },
        );

        $dispatcher = $app->get(EventDispatcher::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
        $dispatcher->dispatch(new NamedEvent('late.event', ['n' => 10]));

        self::assertSame(['late:10'], ProviderRecorder::$calls);
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $cases = [
            ['events' => 'invalid'],
            ['events' => ['listeners' => 'invalid']],
            ['events' => ['listeners' => ['' => static function (): void {
            }]]],
            ['events' => ['listeners' => ['evt' => 123]]],
            ['events' => ['listeners' => ['evt' => []]]],
            ['events' => ['listeners' => ['evt' => [123]]]],
            ['events' => ['listeners' => ['evt' => [[static function (): void {
            }, '10']]]]],
            ['events' => ['subscribers' => 'invalid']],
            ['events' => ['subscribers' => [123]]],
            ['events' => ['subscribers' => ['']]],
        ];

        foreach ($cases as $config) {
            $app = $this->app($config);
            $app->register(new EventServiceProvider());

            try {
                $app->boot();
                self::fail('Expected EventDispatcherException for config: ' . var_export($config, true));
            } catch (EventDispatcherException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    #[Test]
    public function rejectsMissingOrInvalidSubscriberServicesOnBoot(): void
    {
        $missing = $this->app(['events' => ['subscribers' => ['missing.subscriber']]]);
        $missing->register(new EventServiceProvider());

        try {
            $missing->boot();
            self::fail('Expected missing subscriber exception');
        } catch (EventDispatcherException $error) {
            self::assertStringContainsString('missing.subscriber', $error->getMessage());
        }

        $invalid = $this->app(['events' => ['subscribers' => ['app.invalid.subscriber']]]);
        $invalid->getContainer()->value('app.invalid.subscriber', new \stdClass());
        $invalid->register(new EventServiceProvider());

        try {
            $invalid->boot();
            self::fail('Expected invalid subscriber exception');
        } catch (EventDispatcherException $error) {
            self::assertStringContainsString(EventSubscriberInterface::class, $error->getMessage());
        }
    }

    #[Test]
    public function unresolvedListenerServiceThrowsInvalidListenerExceptionOnDispatch(): void
    {
        $app = $this->app([
            'events' => [
                'listeners' => [
                    'broken.event' => 'missing.listener',
                ],
            ],
        ]);
        $app->register(new EventServiceProvider());
        $app->boot();
        $dispatcher = $app->get(EventDispatcher::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);

        $this->expectException(InvalidListenerException::class);
        $dispatcher->dispatch(new NamedEvent('broken.event'));
    }
}

final class ProviderRecorder
{
    /** @var list<string> */
    public static array $calls = [];
}

final class ConfigListenerFixture
{
    public function __invoke(NamedEvent $event): void
    {
        ProviderRecorder::$calls[] = 'class:' . $event->get('n');
    }
}

final class ConfiguredSubscriber implements EventSubscriberInterface
{
    /**
     * @return array<string, callable|string|array{0: callable|string, 1?: int}|list<callable|string|array{0: callable|string, 1?: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'sub.class' => static function (NamedEvent $event): void {
                ProviderRecorder::$calls[] = 'sub-class:' . $event->get('n');
            },
        ];
    }
}

final class ServiceSubscriber implements EventSubscriberInterface
{
    /**
     * @return array<string, callable|string|array{0: callable|string, 1?: int}|list<callable|string|array{0: callable|string, 1?: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'sub.service' => static function (NamedEvent $event): void {
                ProviderRecorder::$calls[] = 'sub-service:' . $event->get('n');
            },
        ];
    }
}
