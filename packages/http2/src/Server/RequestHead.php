<?php

declare(strict_types=1);

namespace Renesans\Http2\Server;

final class RequestHead
{
    private bool $contentLengthResolved;

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function __construct(
        public readonly string $method,
        public readonly string $scheme,
        public readonly string $authority,
        public readonly string $path,
        public readonly array $headers,
        private ?int $contentLengthValue = null,
        bool $contentLengthResolved = false,
    ) {
        $this->contentLengthResolved = $contentLengthResolved;
    }

    /**
     * @return list<string>
     */
    public function getHeaderValues(string $name): array
    {
        $values = [];

        foreach ($this->headers as [$headerName, $value]) {
            if ($headerName === $name) {
                $values[] = $value;
            }
        }

        return $values;
    }

    public function getContentLength(): ?int
    {
        if ($this->contentLengthResolved) {
            return $this->contentLengthValue;
        }
        $this->contentLengthResolved = true;
        $this->contentLengthValue = null;

        foreach ($this->headers as [$headerName, $value]) {
            if ($headerName === 'content-length') {
                $this->contentLengthValue = self::parseContentLength($value);

                return $this->contentLengthValue;
            }
        }

        return null;
    }

    private static function parseContentLength(string $value): ?int
    {
        if ($value === '' || !\ctype_digit($value)) {
            return null;
        }

        $digits = \ltrim($value, '0');

        if ($digits === '') {
            return 0;
        }

        $length = \strlen($digits);

        if ($length > 19 || ($length === 19 && \strcmp($digits, (string) \PHP_INT_MAX) > 0)) {
            return null;
        }

        return (int) $digits;
    }
}
