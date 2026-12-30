<?php

declare(strict_types=1);

namespace Renesans\Events\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Events\CallableResolver;
use Renesans\Events\CallableResolverInterface;
use Renesans\Events\EventDispatcher;
use Renesans\Events\EventInterface;
use Renesans\Events\EventSubscriberInterface;
use Renesans\Events\Exception\InvalidEventException;
use Renesans\Events\Exception\InvalidListenerException;
use Renesans\Events\NamedEvent;
use Renesans\Events\StoppableEventInterface;

final class EventDispatcherTest extends TestCase
{
    #[Test]
    public function dispatchesListenersByPriorityAndRegistrationOrder(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];

        $dispatcher->listen('demo.event', static function () use (&$calls): void {
            $calls[] = 'low';
        }, -10);
        $dispatcher->listen('demo.event', static function () use (&$calls): void {
            $calls[] = 'first-0';
        });
        $dispatcher->listen('demo.event', static function () use (&$calls): void {
            $calls[] = 'second-0';
        });
        $dispatcher->listen('demo.event', static function () use (&$calls): void {
            $calls[] = 'high';
        }, 10);
        $dispatcher->listen('demo.event', static function () use (&$calls): void {
            $calls[] = 'mid';
        }, 5);

        $event = new NamedEvent('demo.event', ['id' => 42]);
        $returned = $dispatcher->dispatch($event);

        self::assertSame($event, $returned);
        self::assertSame(['high', 'mid', 'first-0', 'second-0', 'low'], $calls);
        self::assertSame(42, $event->get('id'));
    }

    #[Test]
    public function emptyDispatcherReturnsEventAndHasNoListeners(): void
    {
        $dispatcher = new EventDispatcher();
        $event = new NamedEvent('nothing.happened');
        $plain = new \stdClass();

        self::assertFalse($dispatcher->hasListeners('nothing.happened'));
        self::assertSame([], $dispatcher->getListeners('nothing.happened'));
        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertSame($plain, $dispatcher->dispatch($plain));
        self::assertSame([], \iterator_to_array($dispatcher->getListenersForEvent($event)));
        self::assertSame('nothing.happened', $event->name());
    }

    #[Test]
    public function supportsWildcardsAndRemoval(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $all = static function () use (&$calls): void {
            $calls[] = 'all';
        };
        $user = static function () use (&$calls): void {
            $calls[] = 'user';
        };
        $order = static function () use (&$calls): void {
            $calls[] = 'order';
        };

        $dispatcher->listen('*', $all, 0);
        $dispatcher->listen('user.*', $user, 5);
        $dispatcher->listen('order.*', $order, 5);

        self::assertTrue($dispatcher->hasListeners('user.created'));
        self::assertTrue($dispatcher->hasListeners('anything'));

        $dispatcher->dispatch(new NamedEvent('user.created'));
        self::assertSame(['user', 'all'], $calls);

        $calls = [];
        $dispatcher->dispatch(new NamedEvent('order.paid'));
        self::assertSame(['order', 'all'], $calls);

        $calls = [];
        $dispatcher->forget('order.*');
        self::assertCount(1, $dispatcher->getListeners('order.paid'));
        self::assertTrue($dispatcher->hasListeners('user.created'));

        $dispatcher->dispatch(new NamedEvent('order.paid'));
        self::assertSame(['all'], $calls);

        $dispatcher->forget('*', $all);
        self::assertFalse($dispatcher->hasListeners('order.paid'));
        self::assertTrue($dispatcher->hasListeners('user.created'));
        self::assertCount(1, $dispatcher->getListeners('user.created'));

        $dispatcher->forget('user.*');
        self::assertFalse($dispatcher->hasListeners('user.created'));
    }

    #[Test]
    public function removesIndividualListenersAndOnceListenersFireOnce(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $first = static function () use (&$calls): void {
            $calls[] = 'first';
        };
        $second = static function () use (&$calls): void {
            $calls[] = 'second';
        };
        $once = static function () use (&$calls): void {
            $calls[] = 'once';
        };

        $dispatcher->listen('evt', $first);
        $dispatcher->listen('evt', $second);
        $dispatcher->listenOnce('evt', $once, 10);

        self::assertCount(3, $dispatcher->getListeners('evt'));

        $dispatcher->dispatch(new NamedEvent('evt'));
        self::assertSame(['once', 'first', 'second'], $calls);

        $calls = [];
        $dispatcher->dispatch(new NamedEvent('evt'));
        self::assertSame(['first', 'second'], $calls);
        self::assertCount(2, $dispatcher->getListeners('evt'));

        $calls = [];
        $dispatcher->removeListener('evt', $first);
        self::assertCount(1, $dispatcher->getListeners('evt'));
        $dispatcher->dispatch(new NamedEvent('evt'));
        self::assertSame(['second'], $calls);

        $calls = [];
        $dispatcher->forget('evt');
        self::assertFalse($dispatcher->hasListeners('evt'));
        $dispatcher->dispatch(new NamedEvent('evt'));
        self::assertSame([], $calls);
    }

    #[Test]
    public function removalDuringDispatchSkipsLaterListeners(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $second = static function () use (&$calls): void {
            $calls[] = 'second';
        };
        $dispatcher->listen('evt', static function () use ($dispatcher, &$calls, $second): void {
            $calls[] = 'first';
            $dispatcher->removeListener('evt', $second);
        }, 10);
        $dispatcher->listen('evt', $second, 5);

        $dispatcher->dispatch(new NamedEvent('evt'));

        self::assertSame(['first'], $calls);
    }

    #[Test]
    public function stopsPropagationBetweenListeners(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $dispatcher->listen('stoppable', static function (StoppableEventInterface $event) use (&$calls): void {
            $calls[] = 'high';
            $event->stopPropagation();
        }, 10);
        $dispatcher->listen('stoppable', static function () use (&$calls): void {
            $calls[] = 'low';
        }, 0);

        $stopped = new NamedEvent('stoppable');
        $dispatcher->dispatch($stopped);

        self::assertSame(['high'], $calls);
        self::assertTrue($stopped->isPropagationStopped());

        $plainDispatcher = new EventDispatcher();
        $plainCalls = [];
        $plainDispatcher->listen(PlainEvent::class, static function (PlainEvent $event) use (&$plainCalls): void {
            $plainCalls[] = 'a';
            $event->value++;
        }, 10);
        $plainDispatcher->listen(PlainEvent::class, static function () use (&$plainCalls): void {
            $plainCalls[] = 'b';
        });
        $plain = new PlainEvent();

        self::assertSame($plain, $plainDispatcher->dispatch($plain));
        self::assertSame(['a', 'b'], $plainCalls);
        self::assertSame(1, $plain->value);
    }

    #[Test]
    public function subscribesSubscribersWithPrioritiesAndLists(): void
    {
        TestSubscriber::$calls = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->subscribe(new TestSubscriber());

        $dispatcher->dispatch(new NamedEvent('sub.event'));
        $dispatcher->dispatch(new NamedEvent('sub.tuple'));
        $dispatcher->dispatch(new NamedEvent('sub.list'));

        self::assertSame(
            ['event-high', 'event-low', 'tuple-high', 'list-high', 'list-low'],
            TestSubscriber::$calls,
        );
    }

    #[Test]
    public function matchesEventNamesClassHierarchyAndInterfaces(): void
    {
        $dispatcher = new EventDispatcher();
        $matched = [];

        $dispatcher->listen('custom.named', static function () use (&$matched): void {
            $matched[] = 'name';
        }, 60);
        $dispatcher->listen(CustomNamedEvent::class, static function () use (&$matched): void {
            $matched[] = 'class';
        }, 50);
        $dispatcher->listen(ParentEvent::class, static function () use (&$matched): void {
            $matched[] = 'parent';
        }, 40);
        $dispatcher->listen(DomainEventInterface::class, static function () use (&$matched): void {
            $matched[] = 'interface';
        }, 30);
        $dispatcher->listen(EventInterface::class, static function () use (&$matched): void {
            $matched[] = 'event-interface';
        }, 20);
        $dispatcher->listen(StoppableEventInterface::class, static function () use (&$matched): void {
            $matched[] = 'stoppable-interface';
        }, 10);

        $event = new CustomNamedEvent();
        $dispatcher->dispatch($event);

        self::assertSame(
            ['name', 'class', 'parent', 'interface', 'event-interface', 'stoppable-interface'],
            $matched,
        );
        self::assertTrue($dispatcher->hasListeners(CustomNamedEvent::class));
        self::assertTrue($dispatcher->hasListeners(ParentEvent::class));
        self::assertTrue($dispatcher->hasListeners(DomainEventInterface::class));

        $listeners = $dispatcher->getListeners(CustomNamedEvent::class);
        self::assertCount(5, $listeners);
    }

    #[Test]
    public function resolvesStringAndCallableListenersThroughResolver(): void
    {
        $dispatcher = new EventDispatcher();
        ListenerLog::$calls = [];

        $dispatcher->listen('str.event', InvokableListenerFixture::class, 0);
        $dispatcher->listen('str.event', MethodListenerFixture::class . '::handle', 5);
        $dispatcher->listen('str.event', ListenerLog::class . '::record', -5);

        $event = new NamedEvent('str.event');
        $dispatcher->dispatch($event);

        self::assertSame(['method', 'invokable', 'static'], ListenerLog::$calls);

        $container = new SimpleContainerResolver();
        $custom = new EventDispatcher($container);
        $custom->listen('custom.listener', 'service.listener');
        $custom->dispatch(new NamedEvent('custom.listener'));
        self::assertTrue($container->called);
    }

    #[Test]
    public function rejectsInvalidListenersAndEvents(): void
    {
        $dispatcher = new EventDispatcher();

        try {
            $dispatcher->listen('', static function (): void {
            });
            self::fail('Expected invalid event exception');
        } catch (InvalidEventException $error) {
            self::assertNotSame('', $error->getMessage());
        }

        foreach (['', 'missing.listener.class', InvokableListenerFixture::class . '::missing', 'stdClass'] as $listener) {
            try {
                $dispatcher->listen('evt', $listener);
                self::fail("Expected invalid listener exception for '{$listener}'");
            } catch (InvalidListenerException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }

        try {
            $dispatcher->listen('evt', RequiredConstructorListenerFixture::class);
            self::fail('Expected invalid listener exception');
        } catch (InvalidListenerException $error) {
            self::assertStringContainsString('constructor', $error->getMessage());
        }

        try {
            $dispatcher->listen('evt', RequiredConstructorListenerFixture::class . '::handle');
            self::fail('Expected invalid listener exception');
        } catch (InvalidListenerException $error) {
            self::assertStringContainsString('constructor', $error->getMessage());
        }

        try {
            $dispatcher->hasListeners('');
            self::fail('Expected invalid event exception');
        } catch (InvalidEventException) {
            self::addToAssertionCount(1);
        }

        try {
            new NamedEvent('   ');
            self::fail('Expected invalid event exception');
        } catch (InvalidEventException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function propagatesListenerExceptionsAndStopsFurtherListeners(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $dispatcher->listenOnce('boom', static function () use (&$calls): void {
            $calls[] = 'once';
            throw new \RuntimeException('listener failed');
        }, 10);
        $dispatcher->listen('boom', static function () use (&$calls): void {
            $calls[] = 'after';
        });

        try {
            $dispatcher->dispatch(new NamedEvent('boom'));
            self::fail('Expected listener exception');
        } catch (\RuntimeException $error) {
            self::assertSame('listener failed', $error->getMessage());
        }

        self::assertSame(['once'], $calls);
        self::assertCount(1, $dispatcher->getListeners('boom'));

        $calls = [];
        $dispatcher->dispatch(new NamedEvent('boom'));
        self::assertSame(['after'], $calls);
    }

    #[Test]
    public function namedEventExposesPayloadAndStoppableState(): void
    {
        $event = new NamedEvent('order.shipped', ['order' => 7, 'nullable' => null]);

        self::assertSame('order.shipped', $event->name());
        self::assertSame(['order' => 7, 'nullable' => null], $event->payload());
        self::assertSame(7, $event->get('order'));
        self::assertNull($event->get('nullable', 'default'));
        self::assertSame('default', $event->get('missing', 'default'));
        self::assertTrue($event->has('nullable'));
        self::assertFalse($event->has('missing'));
        self::assertFalse($event->isPropagationStopped());

        $event->stopPropagation();
        self::assertTrue($event->isPropagationStopped());
    }

    #[Test]
    public function handlesLargeNumberOfListenersAndUsesCachedOrder(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];

        for ($index = 0; $index < 600; $index++) {
            $priority = $index % 7;
            $dispatcher->listen('bulk', static function () use (&$calls, $index): void {
                $calls[] = $index;
            }, $priority);
        }

        for ($run = 0; $run < 3; $run++) {
            /** @var list<int> $calls */
            $calls = [];
            $dispatcher->dispatch(new NamedEvent('bulk'));
            self::assertCount(600, $calls);

            for ($position = 1, $count = \count($calls); $position < $count; $position++) {
                self::assertGreaterThanOrEqual($calls[$position] % 7, $calls[$position - 1] % 7);

                if ($calls[$position - 1] % 7 === $calls[$position] % 7) {
                    self::assertLessThan($calls[$position], $calls[$position - 1]);
                }
            }
        }

        self::assertCount(600, $dispatcher->getListeners('bulk'));
    }

    #[Test]
    public function wildcardPrefixIndexUpdatesOnRemovalForgetAndReAdd(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $exactDeep = static function () use (&$calls): void {
            $calls[] = 'deep';
        };
        $user = static function () use (&$calls): void {
            $calls[] = 'user';
        };
        $all = static function () use (&$calls): void {
            $calls[] = 'all';
        };
        $unrelated = static function () use (&$calls): void {
            $calls[] = 'other';
        };

        $dispatcher->listen('user.profile.*', $exactDeep, 30);
        $dispatcher->listen('user.*', $user, 20);
        $dispatcher->listen('*', $all, 10);
        $dispatcher->listen('order.*', $unrelated, 40);

        $dispatcher->dispatch(new NamedEvent('user.profile.updated'));
        self::assertSame(['deep', 'user', 'all'], $calls);

        $calls = [];
        $dispatcher->dispatch(new NamedEvent('order.paid'));
        self::assertSame(['other', 'all'], $calls);

        $calls = [];
        $dispatcher->removeListener('user.profile.*', $exactDeep);
        $dispatcher->dispatch(new NamedEvent('user.profile.updated'));
        self::assertSame(['user', 'all'], $calls);

        $calls = [];
        $dispatcher->forget('user.*');
        $dispatcher->dispatch(new NamedEvent('user.profile.updated'));
        self::assertSame(['all'], $calls);

        $calls = [];
        $dispatcher->forget('*');
        $dispatcher->listen('user.*', $user, 20);
        $dispatcher->dispatch(new NamedEvent('user.profile.updated'));
        self::assertSame(['user'], $calls);

        $dispatcher->forget('order.*');
        self::assertSame([], $dispatcher->getListeners('order.paid'));
        self::assertTrue($dispatcher->hasListeners('user.created'));
    }

    #[Test]
    public function cachedResolutionInvalidatesOnChangesAndKeepsPriorityOrder(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $low = static function () use (&$calls): void {
            $calls[] = 'low';
        };
        $high = static function () use (&$calls): void {
            $calls[] = 'high';
        };

        $dispatcher->listen('cache.evt', $low, 0);
        self::assertCount(1, $dispatcher->getListeners('cache.evt'));

        $dispatcher->listen('cache.evt', $high, 10);
        self::assertCount(2, $dispatcher->getListeners('cache.evt'));
        $dispatcher->dispatch(new NamedEvent('cache.evt'));
        self::assertSame(['high', 'low'], $calls);

        $calls = [];
        $dispatcher->removeListener('cache.evt', $high);
        $dispatcher->dispatch(new NamedEvent('cache.evt'));
        self::assertSame(['low'], $calls);

        $calls = [];
        $dispatcher->listenOnce('cache.evt', $high, 5);
        $dispatcher->dispatch(new NamedEvent('cache.evt'));
        $dispatcher->dispatch(new NamedEvent('cache.evt'));
        self::assertSame(['high', 'low', 'low'], $calls);
    }

    #[Test]
    public function resolverReusesMetadataAndStaticCallablesButInstantiatesStatefulListeners(): void
    {
        StatefulListenerFixture::$instances = 0;
        $dispatcher = new EventDispatcher();

        $dispatcher->listen('stateful.evt', StatefulListenerFixture::class);
        $dispatcher->listen('stateful.evt', StatefulListenerFixture::class);
        $dispatcher->dispatch(new NamedEvent('stateful.evt'));

        self::assertSame(2, StatefulListenerFixture::$instances);
        self::assertSame(2, StatefulListenerFixture::$calls);

        $calls = [];
        $dispatcher->listen('fn.evt', 'strlen');
        self::assertCount(1, $dispatcher->getListeners('fn.evt'));
        foreach ([0, 1] as $attempt) {
            try {
                $dispatcher->listen('stateful.evt', 'MissingListenerClass::handle');
                self::fail('Expected invalid listener exception');
            } catch (InvalidListenerException $error) {
                self::assertStringContainsString('does not exist', $error->getMessage());
            }
        }

        self::assertSame([], $calls);
    }

    #[Test]
    public function listenerProviderExposesResolvedListenersForObject(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $low = static function () use (&$calls): void {
            $calls[] = 'low';
        };
        $high = static function () use (&$calls): void {
            $calls[] = 'high';
        };
        $dispatcher->listen('provider.event', $low, 0);
        $dispatcher->listen('provider.event', $high, 10);

        $listeners = \iterator_to_array($dispatcher->getListenersForEvent(new NamedEvent('provider.event')));

        self::assertCount(2, $listeners);
        foreach ($listeners as $listener) {
            $listener(new NamedEvent('provider.event'));
        }

        self::assertSame(['high', 'low'], $calls);
    }

    #[Test]
    public function implementsPsr14DispatcherAndListenerProviderAndStopsPsrStoppableEvents(): void
    {
        $dispatcher = new EventDispatcher();

        self::assertInstanceOf(\Psr\EventDispatcher\EventDispatcherInterface::class, $dispatcher);
        self::assertInstanceOf(\Psr\EventDispatcher\ListenerProviderInterface::class, $dispatcher);
        self::assertInstanceOf(\Renesans\Events\EventDispatcherInterface::class, $dispatcher);
        self::assertInstanceOf(\Renesans\Events\ListenerProviderInterface::class, $dispatcher);
        self::assertInstanceOf(
            \Psr\EventDispatcher\StoppableEventInterface::class,
            new NamedEvent('psr.event'),
        );

        $calls = [];
        $dispatcher->listen(PsrOnlyStoppableEvent::class, static function (PsrOnlyStoppableEvent $event) use (&$calls): void {
            $calls[] = 'high';
            $event->stopPropagation();
        }, 10);
        $dispatcher->listen(PsrOnlyStoppableEvent::class, static function () use (&$calls): void {
            $calls[] = 'low';
        }, 0);

        $event = new PsrOnlyStoppableEvent();
        $psrDispatcher = $dispatcher;
        $result = $psrDispatcher->dispatch($event);

        self::assertSame($event, $result);
        self::assertSame(['high'], $calls);
        self::assertTrue($event->isPropagationStopped());

        $provider = $dispatcher;
        $plain = new PlainEvent();
        $infected = static function (PlainEvent $e) use (&$calls): void {
            $calls[] = 'provider:' . $e->value;
        };
        $dispatcher->listen(PlainEvent::class, $infected);
        $listeners = \iterator_to_array($provider->getListenersForEvent($plain));

        self::assertCount(1, $listeners);
        $listeners[0]($plain);
        self::assertSame(['high', 'provider:0'], $calls);
    }

    #[Test]
    public function doesNotInvokeListenersWhenPsrEventIsAlreadyStopped(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $dispatcher->listen(PsrOnlyStoppableEvent::class, static function () use (&$calls): void {
            $calls[] = 'first';
        });
        $event = new PsrOnlyStoppableEvent();
        $event->stopPropagation();

        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertSame([], $calls);
    }
}

final class TestSubscriber implements EventSubscriberInterface
{
    /** @var list<string> */
    public static array $calls = [];

    /**
     * @return array<string, callable|string|array{0: callable|string, 1?: int}|list<callable|string|array{0: callable|string, 1?: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'sub.event' => [
                [static function (): void {
                    self::$calls[] = 'event-low';
                }, 0],
                [static function (): void {
                    self::$calls[] = 'event-high';
                }, 10],
            ],
            'sub.tuple' => [
                static function (): void {
                    self::$calls[] = 'tuple-high';
                },
                10,
            ],
            'sub.list' => [
                [static function (): void {
                    self::$calls[] = 'list-low';
                }, 0],
                [static function (): void {
                    self::$calls[] = 'list-high';
                }, 10],
            ],
        ];
    }
}

interface DomainEventInterface
{
}

class ParentEvent implements EventInterface, StoppableEventInterface
{
    private bool $stopped = false;

    public function name(): string
    {
        return 'parent.event';
    }

    public function isPropagationStopped(): bool
    {
        return $this->stopped;
    }

    public function stopPropagation(): void
    {
        $this->stopped = true;
    }
}

final class CustomNamedEvent extends ParentEvent implements DomainEventInterface
{
    public function name(): string
    {
        return 'custom.named';
    }
}

final class PlainEvent
{
    public int $value = 0;
}

final class PsrOnlyStoppableEvent implements \Psr\EventDispatcher\StoppableEventInterface
{
    private bool $stopped = false;

    public function isPropagationStopped(): bool
    {
        return $this->stopped;
    }

    public function stopPropagation(): void
    {
        $this->stopped = true;
    }
}

final class StatefulListenerFixture
{
    public static int $instances = 0;

    public static int $calls = 0;

    public function __construct()
    {
        self::$instances++;
    }

    public function __invoke(): void
    {
        self::$calls++;
    }
}

final class MissingListenerFixture
{
    public static function handle(): void
    {
    }
}

final class ListenerLog
{
    /** @var list<string> */
    public static array $calls = [];

    public static function record(object $event): void
    {
        unset($event);
        self::$calls[] = 'static';
    }
}

final class InvokableListenerFixture
{
    public function __invoke(object $event): void
    {
        unset($event);
        ListenerLog::$calls[] = 'invokable';
    }
}

final class MethodListenerFixture
{
    public function handle(object $event): void
    {
        unset($event);
        ListenerLog::$calls[] = 'method';
    }
}

final class RequiredConstructorListenerFixture
{
    public function __construct(private readonly string $required)
    {
    }

    public function required(): string
    {
        return $this->required;
    }

    public function __invoke(): void
    {
    }

    public function handle(): void
    {
    }
}

final class SimpleContainerResolver implements CallableResolverInterface
{
    public bool $called = false;

    public function resolve(callable|string $listener): callable
    {
        if ($listener === 'service.listener') {
            return function (): void {
                $this->called = true;
            };
        }

        return (new CallableResolver())->resolve($listener);
    }
}
