<?php

declare(strict_types=1);

namespace Renesans\Events;

interface EventSubscriberInterface
{
    /**
     * @return array<string, callable|string|array{0: callable|string, 1?: int}|list<callable|string|array{0: callable|string, 1?: int}>>
     */
    public static function getSubscribedEvents(): array;
}
