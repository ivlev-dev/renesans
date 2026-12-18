<?php

declare(strict_types=1);

namespace Renesans\Events;

interface ListenerProviderInterface
{
    /**
     * @return iterable<callable>
     */
    public function getListenersForEvent(object $event): iterable;

    public function hasListeners(string $event): bool;
}
