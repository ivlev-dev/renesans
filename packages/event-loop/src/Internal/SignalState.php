<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

use Renesans\EventLoop\SignalWatcher;

final class SignalState
{
    /**
     * @param list<int> $signals
     * @param \Closure(int, SignalWatcher): void $callback
     */
    public function __construct(
        public readonly int $id,
        public readonly array $signals,
        public readonly \Closure $callback,
        public ?SignalWatcher $publicWatcher = null,
        public bool $active = true,
    ) {
    }
}
