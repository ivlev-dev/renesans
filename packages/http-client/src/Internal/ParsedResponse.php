<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

final class ParsedResponse
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $version,
        public readonly string $reason,
        public readonly array $headers,
        public readonly string $body,
        public readonly bool $bodyBounded,
        public readonly bool $hadExtraBytes,
    ) {
    }
}
