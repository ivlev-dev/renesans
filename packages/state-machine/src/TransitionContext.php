<?php

declare(strict_types=1);

namespace Renesans\StateMachine;

final class TransitionContext
{
    public function __construct(
        public readonly string $event,
        public readonly mixed $payload,
        public readonly string $from,
        public readonly string $to,
        public readonly Transition $transition,
        public readonly StateGraph $graph,
        public readonly StateMachine $machine,
    ) {
    }

    public function getContext(): mixed
    {
        return $this->machine->getContext();
    }

    public function setContext(mixed $context): void
    {
        $this->machine->setContext($context);
    }
}
