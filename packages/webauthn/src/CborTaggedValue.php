<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

final readonly class CborTaggedValue
{
    public function __construct(
        public int $tag,
        public mixed $value,
    ) {
    }
}
