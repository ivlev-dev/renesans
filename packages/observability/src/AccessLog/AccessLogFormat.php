<?php

declare(strict_types=1);

namespace Renesans\Observability\AccessLog;

enum AccessLogFormat: string
{
    case Json = 'json';
    case Logfmt = 'logfmt';
}
