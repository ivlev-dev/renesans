<?php

declare(strict_types=1);

namespace Renesans\Orm;

final class EventManager
{
    public const PRE_PERSIST = 'prePersist';

    public const POST_PERSIST = 'postPersist';

    public const PRE_UPDATE = 'preUpdate';

    public const POST_UPDATE = 'postUpdate';

    public const PRE_REMOVE = 'preRemove';

    public const POST_REMOVE = 'postRemove';

    public const POST_LOAD = 'postLoad';

    public const PRE_FLUSH = 'preFlush';

    public const POST_FLUSH = 'postFlush';

    public const ON_CLEAR = 'onClear';

    /** @var array<string, list<callable>> */
    private array $listeners = [];

    public function addEventListener(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    public function removeEventListener(string $event, callable $listener): void
    {
        if (!isset($this->listeners[$event])) {
            return;
        }

        $listeners = $this->listeners[$event];

        foreach ($listeners as $index => $candidate) {
            if ($candidate === $listener) {
                unset($listeners[$index]);
            }
        }

        $this->listeners[$event] = array_values($listeners);
    }

    public function dispatch(string $event, object $entity, ?EntityManager $em = null): void
    {
        foreach ($this->listeners[$event] ?? [] as $listener) {
            $listener($entity, $em);
        }
    }

    public function hasListeners(string $event): bool
    {
        return ($this->listeners[$event] ?? []) !== [];
    }

    /**
     * @return list<string>
     */
    public function getEvents(): array
    {
        return array_keys($this->listeners);
    }

    public function clear(): void
    {
        $this->listeners = [];
    }
}
