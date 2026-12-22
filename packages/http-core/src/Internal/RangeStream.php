<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

final class RangeStream implements StreamInterface
{
    /** @var resource|null */
    private mixed $resource;

    private int $position = 0;

    public function __construct(
        mixed $resource,
        private readonly int $start,
        private readonly int $length,
    ) {
        if (!\is_resource($resource)) {
            throw new InvalidArgumentException('Stream must be a valid resource');
        }

        $this->resource = $resource;

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        if (@\fseek($this->resource, $this->start) !== 0) {
            throw new RuntimeException('Unable to seek to range start');
        }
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
        if (\is_resource($this->resource)) {
            \fclose($this->resource);
        }

        $this->resource = null;
    }

    public function detach()
    {
        $resource = $this->resource;
        $this->resource = null;

        return $resource;
    }

    public function getSize(): int
    {
        return $this->length;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= $this->length;
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $this->length + $offset,
            default => throw new InvalidArgumentException('Invalid seek whence'),
        };

        if ($target < 0 || $target > $this->length) {
            throw new RuntimeException('Unable to seek outside of range');
        }

        $resource = $this->assertAttached();

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        if (@\fseek($resource, $this->start + $target) !== 0) {
            throw new RuntimeException('Unable to seek in stream');
        }

        $this->position = $target;
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Range stream is not writable');
    }

    public function isReadable(): bool
    {
        return $this->resource !== null;
    }

    public function read(int $length): string
    {
        $resource = $this->assertAttached();

        if ($length < 0) {
            throw new InvalidArgumentException('Length must be non-negative');
        }

        if ($length === 0 || $this->position >= $this->length) {
            return '';
        }

        $toRead = \min($length, $this->length - $this->position);

        if ($toRead <= 0) {
            return '';
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $data = @\fread($resource, $toRead);

        if ($data === false) {
            throw new RuntimeException('Unable to read from range stream');
        }

        $this->position += \strlen($data);

        return $data;
    }

    public function getContents(): string
    {
        $this->assertAttached();

        if ($this->position >= $this->length) {
            return '';
        }

        return $this->read($this->length - $this->position);
    }

    public function getMetadata(?string $key = null)
    {
        if (!\is_resource($this->resource)) {
            return $key === null ? [] : null;
        }

        $meta = \stream_get_meta_data($this->resource);

        if ($key === null) {
            return $meta;
        }

        return $meta[$key] ?? null;
    }

    /**
     * @return resource
     */
    private function assertAttached()
    {
        if (!\is_resource($this->resource)) {
            throw new RuntimeException('Stream is detached');
        }

        return $this->resource;
    }
}
