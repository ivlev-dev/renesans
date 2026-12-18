<?php

declare(strict_types=1);

namespace Renesans\Logger;

interface HandlerInterface
{
    public function handle(LogRecord $record): void;

    public function close(): void;
}
