<?php

declare(strict_types=1);

namespace Renesans\Application\Events;

final class ApplicationShuttingDown extends ApplicationEvent
{
    public const string NAME = 'application.shutting_down';

    public function name(): string
    {
        return self::NAME;
    }
}
