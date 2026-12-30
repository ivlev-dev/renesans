<?php

declare(strict_types=1);

namespace Renesans\Server\Internal;

final class BufferBudget
{
    private int $used = 0;

    public function __construct(
        private readonly int $limit,
    ) {
    }

    public function reserve(int $bytes): bool
    {
        if ($bytes <= 0) {
            return true;
        }

        if ($this->limit > 0 && $this->used + $bytes > $this->limit) {
            return false;
        }

        $this->used += $bytes;

        return true;
    }

    public function release(int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        $this->used = \max(0, $this->used - $bytes);
    }

    public function getUsed(): int
    {
        return $this->used;
    }

    public function getLimit(): int
    {
        return $this->limit;
    }
}
