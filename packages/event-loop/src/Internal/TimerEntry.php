<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

final class TimerEntry
{
    /**
     * @param array<int, mixed> $args
     */
    public function __construct(
        public int $id,
        public int $expireAt,
        public bool $periodic,
        public int $interval,
        public \Closure $callback,
        public array $args,
        public bool $active = true,
    ) {
    }
}
