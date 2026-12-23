<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Throwable;

/**
 * Publishes request lifecycle events, isolating the server from dispatcher
 * failures.
 *
 * @internal
 */
final class RequestLifecycleEvents
{
    public function __construct(
        private ?PsrEventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    public function setEventDispatcher(?PsrEventDispatcherInterface $eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
    }

    public function getEventDispatcher(): ?PsrEventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    public function isEnabled(): bool
    {
        return $this->eventDispatcher !== null;
    }

    public function publish(object $event): void
    {
        if ($this->eventDispatcher === null) {
            return;
        }

        try {
            $this->eventDispatcher->dispatch($event);
        } catch (Throwable) {
            // Event listener failure must not break HTTP request processing.
        }
    }
}
