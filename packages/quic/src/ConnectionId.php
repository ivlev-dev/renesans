<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;

/**
 * QUIC Connection ID (RFC 9000 Section 5.1): 0..20 bytes in QUIC v1.
 */
final readonly class ConnectionId
{
    public const int MAX_LENGTH = 20;

    public string $bytes;

    public function __construct(string $bytes)
    {
        if (\strlen($bytes) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('QUIC connection ID must not exceed 20 bytes');
        }

        $this->bytes = $bytes;
    }

    public static function fromHex(string $hex): self
    {
        if (\strlen($hex) % 2 !== 0 || !\ctype_xdigit($hex)) {
            throw new InvalidArgumentException('Invalid hexadecimal connection ID');
        }

        $bytes = \hex2bin($hex);

        if ($bytes === false) {
            throw new InvalidArgumentException('Invalid hexadecimal connection ID');
        }

        return new self($bytes);
    }

    public static function empty(): self
    {
        return new self('');
    }

    public function length(): int
    {
        return \strlen($this->bytes);
    }

    public function isEmpty(): bool
    {
        return $this->bytes === '';
    }

    public function equals(self $other): bool
    {
        return $this->bytes === $other->bytes;
    }

    public function toHex(): string
    {
        return \bin2hex($this->bytes);
    }
}
