<?php

declare(strict_types=1);

namespace Renesans\StateMachine;

final class StateDefinition
{
    /**
     * @param list<\Closure> $entryActions
     * @param list<\Closure> $exitActions
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $initial = false,
        public readonly bool $final = false,
        public readonly array $entryActions = [],
        public readonly array $exitActions = [],
    ) {
    }
}
