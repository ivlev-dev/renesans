<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Renesans\Http\Client\Internal\ResponseBodySource;

final class Http2Response
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly ?int $contentLength,
        public readonly ResponseBodySource $body,
        public readonly bool $noBody,
    ) {
    }
}
