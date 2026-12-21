<?php

declare(strict_types=1);

namespace Renesans\Application\Events;

final class ApplicationShutdown extends ApplicationEvent
{
    public const string NAME = 'application.shutdown';

    public function name(): string
    {
        return self::NAME;
    }
}
