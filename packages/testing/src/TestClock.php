<?php

declare(strict_types=1);

namespace Renesans\Testing;

use Closure;
use InvalidArgumentException;

final class TestClock
{
    private int $timestamp;

    private ?Closure $closure = null;

    public function __construct(?int $timestamp = null)
    {
        $resolved = $timestamp ?? time();

        if ($resolved < 0) {
            throw new InvalidArgumentException('Clock timestamp must not be negative');
        }

        $this->timestamp = $resolved;
    }

    public function __invoke(): int
    {
        return $this->timestamp;
    }

    public function now(): int
    {
        return $this->timestamp;
    }

    public function set(int $timestamp): self
    {
        if ($timestamp < 0) {
            throw new InvalidArgumentException('Clock timestamp must not be negative');
        }

        $this->timestamp = $timestamp;

        return $this;
    }

    public function advance(int $seconds): self
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Clock advance must not be negative');
        }

        $this->timestamp += $seconds;

        return $this;
    }

    public function rewind(int $seconds): self
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Clock rewind must not be negative');
        }

        if ($seconds > $this->timestamp) {
            throw new InvalidArgumentException('Clock can not be rewound before timestamp 0');
        }

        $this->timestamp -= $seconds;

        return $this;
    }

    public function toClosure(): Closure
    {
        return $this->closure ??= fn (): int => $this->timestamp;
    }
}
