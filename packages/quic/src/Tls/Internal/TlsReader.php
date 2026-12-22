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

    private readonly int $length;

    public function __construct(private readonly string $data)
    {
        $this->length = \strlen($data);
    }

    public function remaining(): int
    {
        return $this->length - $this->offset;
    }

    public function offset(): int
    {
        return $this->offset;
    }

    public function read(int $length): string
    {
        if ($length < 0 || $this->offset + $length > $this->length) {
            throw new QuicException('Truncated TLS structure');
        }

        $bytes = \substr($this->data, $this->offset, $length);
        $this->offset += $length;

        return $bytes;
    }

    public function readUint8(): int
    {
        if ($this->offset >= $this->length) {
            throw new QuicException('Truncated TLS structure');
        }

        return \ord($this->data[$this->offset++]);
    }

    public function readUint16(): int
    {
        if ($this->offset + 2 > $this->length) {
            throw new QuicException('Truncated TLS structure');
        }

        $value = (\ord($this->data[$this->offset]) << 8) | \ord($this->data[$this->offset + 1]);
        $this->offset += 2;

        return $value;
    }

    public function readUint24(): int
    {
        if ($this->offset + 3 > $this->length) {
            throw new QuicException('Truncated TLS structure');
        }

        $value = (\ord($this->data[$this->offset]) << 16)
            | (\ord($this->data[$this->offset + 1]) << 8)
            | \ord($this->data[$this->offset + 2]);
        $this->offset += 3;

        return $value;
    }

    public function readUint32(): int
    {
        if ($this->offset + 4 > $this->length) {
            throw new QuicException('Truncated TLS structure');
        }

        $value = (\ord($this->data[$this->offset]) << 24)
            | (\ord($this->data[$this->offset + 1]) << 16)
            | (\ord($this->data[$this->offset + 2]) << 8)
            | \ord($this->data[$this->offset + 3]);
        $this->offset += 4;

        return $value;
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
