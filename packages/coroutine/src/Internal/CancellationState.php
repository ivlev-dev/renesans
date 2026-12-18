<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Internal;

final class CancellationState
{
    public bool $cancelled = false;

    public ?\Throwable $reason = null;

    /** @var array<int, callable(): void> */
    public array $callbacks = [];

    public int $nextId = 0;
}
