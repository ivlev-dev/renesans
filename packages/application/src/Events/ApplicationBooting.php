<?php

declare(strict_types=1);

namespace Renesans\Application\Events;

final class ApplicationBooting extends ApplicationEvent
{
    public const string NAME = 'application.booting';

    public function name(): string
    {
        return self::NAME;
    }
}
