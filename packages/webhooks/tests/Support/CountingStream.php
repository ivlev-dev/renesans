<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests\Support;

use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Stringable;

/**
 * Minimal read-only PSR-7 stream that records how many bytes were read.
 */
final class CountingStream implements StreamInterface, Stringable
{
    private int $position = 0;

    private bool $closed = false;

    public int $bytesRead = 0;

    public function __construct(private readonly string $content)
    {
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function __toString(): string
    {
        return $this->content;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        $this->closed = true;

        return null;
    }

    public function getSize(): ?int
    {
        return strlen($this->content);
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= strlen($this->content);
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->position = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen($this->content) + $offset,
            default => throw new RuntimeException('Unsupported seek mode'),
        };
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Stream is read-only');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new RuntimeException('Stream is closed');
        }

        if ($length < 0) {
            throw new RuntimeException('Read length must not be negative');
        }

        $chunk = substr($this->content, $this->position, $length);
        $this->position += strlen($chunk);
        $this->bytesRead += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        return $this->read(strlen($this->content));
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }
}
