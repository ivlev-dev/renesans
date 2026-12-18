<?php

declare(strict_types=1);

namespace Renesans\Events;

interface StoppableEventInterface
{
    public function isPropagationStopped(): bool;

    public function stopPropagation(): void;
}
