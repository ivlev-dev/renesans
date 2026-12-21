<?php

declare(strict_types=1);

namespace Renesans\Events;

use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Renesans\Coroutine\Future;

interface EventDispatcherInterface extends PsrEventDispatcherInterface
{
    public function listen(string $event, callable|string $listener, int $priority = 0): void;

    public function listenOnce(string $event, callable|string $listener, int $priority = 0): void;

    public function subscribe(EventSubscriberInterface $subscriber): void;

    public function removeListener(string $event, callable|string $listener): void;

    public function forget(string $event, callable|string|null $listener = null): void;

    /**
     * @return list<callable>
     */
    public function getListeners(string $event): array;

    public function hasListeners(string $event): bool;

    public function dispatch(object $event): object;

    /**
     * @return Future<object>
     */
    public function dispatchAsync(object $event): Future;
}
