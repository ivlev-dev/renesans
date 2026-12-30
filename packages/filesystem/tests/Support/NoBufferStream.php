<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests\Support;

use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\Stream;
use RuntimeException;

final class NoBufferStream implements StreamInterface
{
    private Stream $inner;

    public int $reads = 0;

    public function __construct(string $content)
    {
        $this->inner = new Stream($content);
    }

    public function __toString(): string
    {
        return $this->inner->__toString();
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
    }

    public function rewind(): void
    {
        $this->inner->rewind();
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
        $this->reads++;

        return $this->inner->read($length);
    }

    public function getContents(): string
    {
        throw new RuntimeException('Stream contents must not be buffered');
    }

    public function getMetadata(?string $key = null)
    {
        return $this->inner->getMetadata($key);
    }
}
