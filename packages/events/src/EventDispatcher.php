<?php

declare(strict_types=1);

namespace Renesans\Events;

use Psr\EventDispatcher\StoppableEventInterface as PsrStoppableEventInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\Events\Exception\InvalidEventException;
use Renesans\Events\Exception\InvalidListenerException;
use Renesans\Events\Internal\ListenerRegistration;

use function Renesans\Coroutine\async;

final class EventDispatcher implements EventDispatcherInterface, ListenerProviderInterface
{
    /** @var array<string, list<ListenerRegistration>> */
    private array $listenersByEvent = [];

    /** @var array<string, true> */
    private array $wildcardPrefixes = [];

    /** @var array<int, int> */
    private array $wildcardPrefixLengths = [];

    /** @var array<string, array{version: int, list: list<ListenerRegistration>}> */
    private array $resolvedCache = [];

    /** @var array<string, array{names: list<string>, key: string}> */
    private array $expandedNamesCache = [];

    /** @var array<string, array{names: list<string>, key: string}> */
    private array $eventNamesCache = [];

    private int $nextId = 0;

    private int $version = 0;

    private static ?CallableResolver $defaultResolver = null;

    private readonly CallableResolverInterface $resolver;

    public function __construct(?CallableResolverInterface $resolver = null)
    {
        $this->resolver = $resolver ?? (self::$defaultResolver ??= new CallableResolver());
    }

    public function listen(string $event, callable|string $listener, int $priority = 0): void
    {
        $this->addListener($event, $listener, $priority, false);
    }

    public function listenOnce(string $event, callable|string $listener, int $priority = 0): void
    {
        $this->addListener($event, $listener, $priority, true);
    }

    public function subscribe(EventSubscriberInterface $subscriber): void
    {
        foreach ($subscriber::getSubscribedEvents() as $event => $spec) {
            if (\trim($event) === '') {
                throw new InvalidEventException('Subscriber event name must not be empty');
            }

            $this->registerSubscriberSpec($event, $spec);
        }
    }

    public function removeListener(string $event, callable|string $listener): void
    {
        $registrations = $this->listenersByEvent[$event] ?? null;

        if ($registrations === null) {
            return;
        }

        $removed = false;

        foreach ($registrations as $registration) {
            if ($registration->listener === $listener) {
                $registration->active = false;
                $removed = true;
            }
        }

        if (!$removed) {
            return;
        }

        $this->pruneEvent($event);
    }

    public function forget(string $event, callable|string|null $listener = null): void
    {
        if ($listener !== null) {
            $this->removeListener($event, $listener);
            return;
        }

        if (!isset($this->listenersByEvent[$event])) {
            return;
        }

        foreach ($this->listenersByEvent[$event] as $registration) {
            $registration->active = false;
        }

        unset($this->listenersByEvent[$event]);
        $this->unregisterWildcardEvent($event);
        $this->invalidate();
    }

    /**
     * @return list<callable>
     */
    public function getListeners(string $event): array
    {
        if (\trim($event) === '') {
            throw new InvalidEventException('Event name must not be empty');
        }

        $registrations = $this->resolveRegistrations($this->expandNamesInfo($event));
        $listeners = [];

        foreach ($registrations as $registration) {
            if ($registration->active) {
                $listeners[] = $registration->callable;
            }
        }

        return $listeners;
    }

    public function hasListeners(string $event): bool
    {
        if (\trim($event) === '') {
            throw new InvalidEventException('Event name must not be empty');
        }

        foreach ($this->resolveRegistrations($this->expandNamesInfo($event)) as $registration) {
            if ($registration->active) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return iterable<callable>
     */
    public function getListenersForEvent(object $event): iterable
    {
        foreach ($this->resolveRegistrations($this->resolveEventInfo($event)) as $registration) {
            if ($registration->active) {
                yield $registration->callable;
            }
        }
    }

    public function dispatch(object $event): object
    {
        $registrations = $this->resolveRegistrations($this->resolveEventInfo($event));
        $stoppable = $event instanceof PsrStoppableEventInterface;

        if ($stoppable && $event->isPropagationStopped()) {
            return $event;
        }

        foreach ($registrations as $registration) {
            if (!$registration->active) {
                continue;
            }

            if ($registration->once) {
                $this->prepare($registration);
            }

            $result = ($registration->callable)($event);

            if ($result instanceof Future) {
                $result->getDeferred()->enableUnhandledReporting();
            }

            if ($stoppable && $event->isPropagationStopped()) {
                break;
            }
        }

        return $event;
    }

    /**
     * @return Future<object>
     */
    public function dispatchAsync(object $event): Future
    {
        $current = Coroutine::getCurrent();

        if ($current === null) {
            return async(function () use ($event): object {
                /** @var Deferred<object> $deferred */
                $deferred = new Deferred();
                $this->dispatchAsyncListeners($event, $deferred, false);

                return $deferred->getFuture()->await();
            });
        }

        /** @var Deferred<object> $deferred */
        $deferred = new Deferred($current->getLoop());
        $deferred->enableUnhandledReporting();
        $this->dispatchAsyncListeners($event, $deferred, true);

        return $deferred->getFuture();
    }

    /**
     * @param Deferred<object> $deferred
     * @param list<ListenerRegistration>|null $registrations
     */
    private function dispatchAsyncListeners(
        object $event,
        Deferred $deferred,
        bool $deferPending,
        int $startIndex = 0,
        ?array $registrations = null,
        ?bool $stoppable = null,
    ): void {
        try {
            if ($registrations === null) {
                $registrations = $this->resolveRegistrations($this->resolveEventInfo($event));
                $stoppable = $event instanceof PsrStoppableEventInterface;
            }

            if ($stoppable === true && $event instanceof PsrStoppableEventInterface && $event->isPropagationStopped()) {
                if (!$deferred->isSettled()) {
                    $deferred->resolve($event);
                }

                return;
            }

            $count = \count($registrations);

            for ($index = $startIndex; $index < $count; $index++) {
                $registration = $registrations[$index];

                if (!$registration->active) {
                    continue;
                }

                if ($registration->once) {
                    $this->prepare($registration);
                }

                $result = ($registration->callable)($event);

                if ($result instanceof Future) {
                    if ($result->isSettled()) {
                        $result->await();
                    } elseif ($deferPending) {
                        $nextIndex = $index + 1;
                        $deferredRegistrations = $registrations;
                        $deferredStoppable = $stoppable === true;
                        async(function () use (
                            $result,
                            $event,
                            $deferred,
                            $deferredRegistrations,
                            $deferredStoppable,
                            $nextIndex,
                        ): void {
                            try {
                                $result->await();
                            } catch (\Throwable $error) {
                                if ($deferred->isSettled()) {
                                    $deferred->getLoop()->queue(static function () use ($error): void {
                                        throw $error;
                                    });
                                } else {
                                    $deferred->reject($error);
                                }

                                return;
                            }

                            if ($deferredStoppable && $event instanceof PsrStoppableEventInterface && $event->isPropagationStopped()) {
                                if (!$deferred->isSettled()) {
                                    $deferred->resolve($event);
                                }

                                return;
                            }

                            $this->dispatchAsyncListeners(
                                $event,
                                $deferred,
                                false,
                                $nextIndex,
                                $deferredRegistrations,
                                $deferredStoppable,
                            );
                        });

                        return;
                    } else {
                        $result->await();
                    }
                }

                if ($stoppable && $event instanceof PsrStoppableEventInterface && $event->isPropagationStopped()) {
                    if (!$deferred->isSettled()) {
                        $deferred->resolve($event);
                    }

                    return;
                }
            }

            if (!$deferred->isSettled()) {
                $deferred->resolve($event);
            }
        } catch (\Throwable $error) {
            if ($deferred->isSettled()) {
                $deferred->getLoop()->queue(static function () use ($error): void {
                    throw $error;
                });
            } else {
                $deferred->reject($error);
            }
        }
    }

    private function addListener(string $event, callable|string $listener, int $priority, bool $once): void
    {
        $event = \trim($event);

        if ($event === '') {
            throw new InvalidEventException('Event name must not be empty');
        }

        $resolved = $this->resolver->resolve($listener);
        $registration = new ListenerRegistration(
            ++$this->nextId,
            $event,
            $priority,
            $listener,
            $resolved instanceof \Closure ? $resolved : \Closure::fromCallable($resolved),
            $once,
        );

        $this->listenersByEvent[$event][] = $registration;

        if (\str_ends_with($event, '*')) {
            $prefix = \substr($event, 0, -1);

            if (!isset($this->wildcardPrefixes[$prefix])) {
                $this->wildcardPrefixes[$prefix] = true;
                $length = \strlen($prefix);
                $this->wildcardPrefixLengths[$length] = ($this->wildcardPrefixLengths[$length] ?? 0) + 1;
            }
        }

        $this->invalidate();
    }

    private function registerSubscriberSpec(string $event, mixed $spec): void
    {
        if (\is_array($spec)) {
            if (\is_callable($spec)) {
                $this->listen($event, $spec);
                return;
            }

            if ($spec === [] || !\array_is_list($spec)) {
                throw new InvalidListenerException("Invalid subscriber listener for event '{$event}'");
            }

            if ($this->isPriorityTuple($spec)) {
                $listener = $spec[0];
                $priority = $spec[1];

                if (!\is_string($listener) && !\is_callable($listener)) {
                    throw new InvalidListenerException("Invalid subscriber listener for event '{$event}'");
                }

                $this->listen($event, $listener, $priority);
                return;
            }

            foreach ($spec as $entry) {
                $this->registerSubscriberEntry($event, $entry);
            }

            return;
        }

        if (\is_string($spec) || \is_callable($spec)) {
            $this->listen($event, $spec);
            return;
        }

        throw new InvalidListenerException("Invalid subscriber listener for event '{$event}'");
    }

    private function registerSubscriberEntry(string $event, mixed $entry): void
    {
        if (\is_array($entry)) {
            if (\is_callable($entry)) {
                $this->listen($event, $entry);
                return;
            }

            if ($this->isPriorityTuple($entry)) {
                $listener = $entry[0];
                $priority = $entry[1];

                if (!\is_string($listener) && !\is_callable($listener)) {
                    throw new InvalidListenerException("Invalid subscriber listener for event '{$event}'");
                }

                $this->listen($event, $listener, $priority);
                return;
            }

            throw new InvalidListenerException("Invalid subscriber listener for event '{$event}'");
        }

        if (\is_string($entry) || \is_callable($entry)) {
            $this->listen($event, $entry);
            return;
        }

        throw new InvalidListenerException("Invalid subscriber listener for event '{$event}'");
    }

    /**
     * @param array<array-key, mixed> $tuple
     */
    private function isPriorityTuple(array $tuple): bool
    {
        if (\count($tuple) !== 2 || !isset($tuple[0], $tuple[1]) || !\is_int($tuple[1])) {
            return false;
        }

        return \is_string($tuple[0]) || \is_callable($tuple[0]);
    }

    /**
     * @return array{names: list<string>, key: string}
     */
    private function resolveEventInfo(object $event): array
    {
        if ($event instanceof EventInterface) {
            $name = $event->name();

            if (\trim($name) === '') {
                throw new InvalidEventException('Event name must not be empty');
            }

            $class = $event::class;
            $cacheKey = $class . "\0" . $name;
            $cached = $this->eventNamesCache[$cacheKey] ?? null;

            if ($cached !== null) {
                return $cached;
            }

            $classNames = $this->expandNamesInfo($class)['names'];
            $names = \in_array($name, $classNames, true) ? $classNames : [$name, ...$classNames];
            $info = ['names' => $names, 'key' => \implode("\0", $names)];

            if (\count($this->eventNamesCache) >= 512) {
                $this->eventNamesCache = [];
            }

            $this->eventNamesCache[$cacheKey] = $info;

            return $info;
        }

        return $this->expandNamesInfo($event::class);
    }

    /**
     * @return array{names: list<string>, key: string}
     */
    private function expandNamesInfo(string $name): array
    {
        $cached = $this->expandedNamesCache[$name] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $names = [$name];

        if (\class_exists($name) || \interface_exists($name)) {
            foreach (\class_parents($name) ?: [] as $parent) {
                $names[] = $parent;
            }

            foreach (\class_implements($name) ?: [] as $interface) {
                $names[] = $interface;
            }
        }

        $names = \array_values(\array_unique($names));
        $info = ['names' => $names, 'key' => \implode("\0", $names)];

        if (\count($this->expandedNamesCache) >= 512) {
            $this->expandedNamesCache = [];
        }

        $this->expandedNamesCache[$name] = $info;

        return $info;
    }

    /**
     * @param array{names: list<string>, key: string} $info
     * @return list<ListenerRegistration>
     */
    private function resolveRegistrations(array $info): array
    {
        $cacheKey = $info['key'];
        $cached = $this->resolvedCache[$cacheKey] ?? null;

        if ($cached !== null && $cached['version'] === $this->version) {
            return $cached['list'];
        }

        $names = $info['names'];
        $matched = [];

        foreach ($names as $name) {
            foreach ($this->listenersByEvent[$name] ?? [] as $registration) {
                $matched[$registration->id] = $registration;
            }
        }

        if ($this->wildcardPrefixes !== []) {
            if (isset($this->wildcardPrefixes[''])) {
                foreach ($this->listenersByEvent['*'] ?? [] as $registration) {
                    $matched[$registration->id] = $registration;
                }
            }

            if (\count($this->wildcardPrefixLengths) > (isset($this->wildcardPrefixes['']) ? 1 : 0)) {
                $lengths = \array_keys($this->wildcardPrefixLengths);
                \sort($lengths);

                foreach ($names as $name) {
                    $nameLength = \strlen($name);

                    foreach ($lengths as $length) {
                        if ($length === 0) {
                            continue;
                        }

                        if ($length > $nameLength) {
                            break;
                        }

                        $prefix = \substr($name, 0, $length);

                        if (!isset($this->wildcardPrefixes[$prefix])) {
                            continue;
                        }

                        foreach ($this->listenersByEvent[$prefix . '*'] ?? [] as $registration) {
                            $matched[$registration->id] = $registration;
                        }
                    }
                }
            }
        }

        $list = \array_values($matched);

        \usort(
            $list,
            static fn (ListenerRegistration $a, ListenerRegistration $b): int => $b->priority <=> $a->priority
                ?: $a->id <=> $b->id,
        );

        if (\count($this->resolvedCache) >= 256) {
            $this->resolvedCache = [];
        }

        $this->resolvedCache[$cacheKey] = ['version' => $this->version, 'list' => $list];

        return $list;
    }

    private function prepare(ListenerRegistration $registration): void
    {
        $registration->active = false;
        $this->pruneEvent($registration->event);
    }

    private function pruneEvent(string $event): void
    {
        $registrations = $this->listenersByEvent[$event] ?? null;

        if ($registrations === null) {
            return;
        }

        $remaining = [];

        foreach ($registrations as $registration) {
            if ($registration->active) {
                $remaining[] = $registration;
            }
        }

        if ($remaining === []) {
            unset($this->listenersByEvent[$event]);
            $this->unregisterWildcardEvent($event);
        } else {
            $this->listenersByEvent[$event] = $remaining;
        }

        $this->invalidate();
    }

    private function unregisterWildcardEvent(string $event): void
    {
        if (!\str_ends_with($event, '*')) {
            return;
        }

        $prefix = \substr($event, 0, -1);

        if (!isset($this->wildcardPrefixes[$prefix])) {
            return;
        }

        unset($this->wildcardPrefixes[$prefix]);
        $length = \strlen($prefix);
        $count = ($this->wildcardPrefixLengths[$length] ?? 1) - 1;

        if ($count <= 0) {
            unset($this->wildcardPrefixLengths[$length]);
        } else {
            $this->wildcardPrefixLengths[$length] = $count;
        }
    }

    private function invalidate(): void
    {
        $this->version++;
        $this->resolvedCache = [];
    }
}
