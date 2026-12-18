<?php

declare(strict_types=1);

namespace Renesans\Mailer\Transport;

enum SmtpAuthMethod: string
{
    case Auto = 'auto';
    case Plain = 'plain';
    case Login = 'login';
    case None = 'none';
}
