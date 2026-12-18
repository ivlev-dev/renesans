<?php

declare(strict_types=1);

namespace Renesans\Mailer\Transport;

use Renesans\Mailer\Message;

final class NullTransport implements TransportInterface
{
    public function send(Message $message, ?string $mime = null): void
    {
    }
}
