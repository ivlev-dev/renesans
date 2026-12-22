<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;

final readonly class HandshakeMessage
{
    public function __construct(
        public HandshakeType $type,
        public string $body,
    ) {
        if (\strlen($body) > 0xFF_FFFF) {
            throw new InvalidArgumentException('TLS handshake body exceeds 24-bit length');
        }
    }

    public function encode(): string
    {
        $length = \strlen($this->body);

        return \pack('C', $this->type->value)
            . \chr(($length >> 16) & 0xFF)
            . \chr(($length >> 8) & 0xFF)
            . \chr($length & 0xFF)
            . $this->body;
    }

    public static function decode(string $data, int &$offset = 0): self
    {
        $length = \strlen($data);

        if ($offset < 0 || $offset + 4 > $length) {
            throw new QuicException('Truncated TLS handshake header');
        }

        $rawType = \ord($data[$offset]);
        $type = HandshakeType::tryFrom($rawType);

        if ($type === null) {
            throw new QuicException('Unsupported TLS handshake type: ' . $rawType);
        }

        $bodyLength = (\ord($data[$offset + 1]) << 16)
            | (\ord($data[$offset + 2]) << 8)
            | \ord($data[$offset + 3]);

        if ($offset + 4 + $bodyLength > $length) {
            throw new QuicException('Truncated TLS handshake body');
        }

        $body = \substr($data, $offset + 4, $bodyLength);
        $offset += 4 + $bodyLength;

        return new self($type, $body);
    }
}
