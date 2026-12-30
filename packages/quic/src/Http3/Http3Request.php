<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

final class Http3Request
{
    /**
     * @param list<array{0: string, 1: string}> $headers
     * @param list<array{0: string, 1: string}> $trailers
     */
    public function __construct(
        public readonly int $streamId,
        public readonly string $method,
        public readonly string $path,
        public readonly string $authority,
        public readonly string $scheme,
        public readonly ?string $protocol,
        public readonly array $headers,
        public string $body = '',
        public bool $finished = false,
        public bool $cancelled = false,
        public ?int $cancelErrorCode = null,
        public ?Http3Priority $priority = null,
        public array $trailers = [],
    ) {
    }

    public function header(string $name): ?string
    {
        $name = \strtolower($name);

        foreach ($this->headers as [$headerName, $value]) {
            if (\strtolower($headerName) === $name) {
                return $value;
            }
        }

        return null;
    }
}
