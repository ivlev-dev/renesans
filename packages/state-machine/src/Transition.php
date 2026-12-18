<?php

declare(strict_types=1);

namespace Renesans\StateMachine;

final class Transition
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly string $event,
        public readonly ?\Closure $guard = null,
        public readonly ?\Closure $action = null,
        public readonly int $priority = 0,
        public readonly int $order = 0,
    ) {
    }

    public function getName(): string
    {
        return "{$this->from} --{$this->event}--> {$this->to}";
    }

    public function hasGuard(): bool
    {
        return $this->guard !== null;
    }

    public function hasAction(): bool
    {
        return $this->action !== null;
    }
}
