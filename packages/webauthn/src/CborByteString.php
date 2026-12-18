<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

final readonly class CborByteString
{
    public function __construct(
        public string $value,
    ) {
    }
}
