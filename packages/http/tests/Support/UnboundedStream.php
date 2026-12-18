<?php

declare(strict_types=1);

namespace Renesans\Http\Tests\Support;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

final class UnboundedStream implements StreamInterface
{
    private int $position = 0;

    public function __construct(
        private readonly string $data,
        private readonly int $chunkSize = 3,
    ) {
    }

    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        $this->position = \strlen($this->data);
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= \strlen($this->data);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('Stream is not seekable');
    }

    public function rewind(): void
    {
        throw new RuntimeException('Stream is not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Stream is not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        if ($length < 0) {
            throw new InvalidArgumentException('Length must be non-negative');
        }

        if ($length === 0 || $this->eof()) {
            return '';
        }

        $take = \min($length, $this->chunkSize, \strlen($this->data) - $this->position);
        $chunk = \substr($this->data, $this->position, $take);
        $this->position += \strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $result = '';

        while (!$this->eof()) {
            $result .= $this->read(65536);
        }

        return $result;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
