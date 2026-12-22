<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

enum ApiVersionSource: string
{
    case Header = 'header';
    case Accept = 'accept';
    case Path = 'path';
    case Default = 'default';
    case Resolver = 'resolver';
}
