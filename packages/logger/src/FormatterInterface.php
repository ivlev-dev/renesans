<?php

declare(strict_types=1);

namespace Renesans\Logger;

interface FormatterInterface
{
    public function format(LogRecord $record): string;
}
