<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use Psr\Http\Message\StreamInterface;
use Renesans\WebDav\Exceptions\PayloadTooLargeException;
use RuntimeException;

final class LimitedStream implements StreamInterface
{
    private int $read = 0;

    public function __construct(
        private readonly StreamInterface $inner,
        private readonly int $maxBytes,
    ) {
        if ($maxBytes < 1) {
            throw new RuntimeException('Upload limit must be positive');
        }
    }

    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (\Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function detach()
    {
        return $this->inner->detach();
    }

    public function getSize(): ?int
    {
        return $this->inner->getSize();
    }

    public function tell(): int
    {
        return $this->inner->tell();
    }

    public function eof(): bool
    {
        return $this->inner->eof();
    }

    public function isSeekable(): bool
    {
        return $this->inner->isSeekable();
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->inner->seek($offset, $whence);
        $this->read = max(0, $this->inner->tell());
    }

    public function rewind(): void
    {
        $this->inner->rewind();
        $this->read = 0;
    }

    public function isWritable(): bool
    {
        return $this->inner->isWritable();
    }

    public function write(string $string): int
    {
        return $this->inner->write($string);
    }

    public function isReadable(): bool
    {
        return $this->inner->isReadable();
    }

    public function read(int $length): string
    {
        if ($length <= 0) {
            return '';
        }

        $remaining = $this->maxBytes - $this->read;
        $chunk = $this->inner->read(min($length, max(1, $remaining + 1)));

        if ($chunk === '') {
            return '';
        }

        if (strlen($chunk) > $remaining) {
            throw new PayloadTooLargeException('Upload exceeds the configured maximum size');
        }

        $this->read += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $buffer = '';

        while (!$this->eof()) {
            $chunk = $this->read(65536);

            if ($chunk === '') {
                break;
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }

    public function getMetadata(?string $key = null)
    {
        return $this->inner->getMetadata($key);
    }
}
