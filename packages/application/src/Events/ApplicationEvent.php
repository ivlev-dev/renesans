<?php

declare(strict_types=1);

namespace Renesans\Application\Events;

use Psr\EventDispatcher\StoppableEventInterface;
use Renesans\Application\Application;

abstract class ApplicationEvent implements StoppableEventInterface
{
    private bool $propagationStopped = false;

    public function __construct(
        private readonly Application $application,
    ) {
    }

    public function getApplication(): Application
    {
        return $this->application;
    }

    abstract public function name(): string;

    public function isPropagationStopped(): bool
    {
        return $this->propagationStopped;
    }

    public function stopPropagation(): void
    {
        $this->propagationStopped = true;
    }
}
