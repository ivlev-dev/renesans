<?php

declare(strict_types=1);

namespace Renesans\Filesystem;

enum Visibility: string
{
    case Public = 'public';
    case Private = 'private';
}
