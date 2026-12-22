<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class EmptyStream implements StreamInterface
{
    private int $position = 0;

    public function __toString(): string
    {
        return '';
    }

    public function close(): void
    {
        $this->position = 0;
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): int
    {
        return 0;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return true;
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        $position = match ($whence) {
            \SEEK_SET => $offset,
            \SEEK_CUR => $this->position + $offset,
            \SEEK_END => $offset,
            default => throw new RuntimeException('Invalid seek whence'),
        };

        if ($position < 0) {
            throw new RuntimeException('Unable to seek in stream');
        }

        $this->position = $position;
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function isWritable(): bool
    {
        return true;
    }

    public function write(string $string): int
    {
        $length = \strlen($string);
        $this->position += $length;

        return $length;
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        return '';
    }

    public function getContents(): string
    {
        return '';
    }

    public function getMetadata(?string $key = null)
    {
        $meta = [
            'timed_out' => false,
            'blocked' => true,
            'eof' => true,
            'wrapper_type' => 'PHP',
            'stream_type' => 'MEMORY',
            'mode' => 'r+b',
            'unread_bytes' => 0,
            'seekable' => true,
            'uri' => 'php://temp',
        ];

        return $key === null ? $meta : ($meta[$key] ?? null);
    }
}
