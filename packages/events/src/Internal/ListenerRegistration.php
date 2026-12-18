<?php

declare(strict_types=1);

namespace Renesans\Events\Internal;

final class ListenerRegistration
{
    public bool $active = true;

    /**
     * @param callable|string $listener
     */
    public function __construct(
        public readonly int $id,
        public readonly string $event,
        public readonly int $priority,
        public readonly mixed $listener,
        public readonly \Closure $callable,
        public readonly bool $once,
    ) {
    }
}
