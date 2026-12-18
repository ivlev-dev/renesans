<?php

declare(strict_types=1);

namespace Renesans\Mailer\Transport;

enum SmtpEncryption: string
{
    case None = 'none';
    case StartTls = 'starttls';
    case Tls = 'tls';
}
