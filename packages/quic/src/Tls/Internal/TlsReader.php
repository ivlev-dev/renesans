<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Renesans\Quic\QuicException;

/**
 * Bounds-checked big-endian reader for TLS wire structures.
 */
final class TlsReader
{
    private int $offset = 0;

    public function __construct(private readonly string $data)
    {
    }

    public function remaining(): int
    {
        return \strlen($this->data) - $this->offset;
    }

    public function offset(): int
    {
        return $this->offset;
    }

    public function read(int $length): string
    {
        if ($length < 0 || $this->offset + $length > \strlen($this->data)) {
            throw new QuicException('Truncated TLS structure');
        }

        $bytes = \substr($this->data, $this->offset, $length);
        $this->offset += $length;

        return $bytes;
    }

    public function readUint8(): int
    {
        return \ord($this->read(1));
    }

    public function readUint16(): int
    {
        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('n', $this->read(2)) ?: [1 => 0];

        return $unpacked[1];
    }

    public function readUint24(): int
    {
        $bytes = $this->read(3);

        return (\ord($bytes[0]) << 16) | (\ord($bytes[1]) << 8) | \ord($bytes[2]);
    }

    public function readUint32(): int
    {
        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('N', $this->read(4)) ?: [1 => 0];

        return $unpacked[1];
    }

    public function readVector8(): string
    {
        return $this->read($this->readUint8());
    }

    public function readVector16(): string
    {
        return $this->read($this->readUint16());
    }

    public function readVector24(): string
    {
        return $this->read($this->readUint24());
    }

    public function assertEnd(): void
    {
        if ($this->remaining() !== 0) {
            throw new QuicException('Trailing TLS structure bytes');
        }
    }
}
