<?php

declare(strict_types=1);

namespace Renesans\Mailer\Transport;

use Renesans\Mailer\Message;

interface TransportInterface
{
    public function send(Message $message, ?string $mime = null): void;
}
