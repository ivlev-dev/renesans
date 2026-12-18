<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

final readonly class CborMap
{
    /**
     * @param array<int|string, mixed> $entries
     */
    public function __construct(
        public array $entries,
    ) {
    }
}
