<?php

declare(strict_types=1);

namespace Renesans\Application\Events;

final class ApplicationBooted extends ApplicationEvent
{
    public const string NAME = 'application.booted';

    public function name(): string
    {
        return self::NAME;
    }
}
