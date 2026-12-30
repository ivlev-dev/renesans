<?php

declare(strict_types=1);

namespace Renesans\Encryption;

enum KeyDerivation: string
{
    case V1Legacy = 'v1-legacy';
    case V2 = 'v2';
}
