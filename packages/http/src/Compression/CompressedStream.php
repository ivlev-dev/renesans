<?php

declare(strict_types=1);

namespace Renesans\Http\Compression;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

final class CompressedStream implements StreamInterface
{
    private CompressionEncoder $encoder;

    private string $prefix;

    private string $buffer = '';

    private bool $sourceFinished = false;

    private bool $finished = false;

    private int $position = 0;

    private bool $closed = false;

    public function __construct(
        private readonly StreamInterface $source,
        CompressionAlgorithm $algorithm,
        CompressionOptions $options,
        string $prefix = '',
    ) {
        $this->encoder = new CompressionEncoder($algorithm, $options);
        $this->prefix = $prefix;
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
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->source->close();
        $this->encoder->close();
        $this->buffer = '';
        $this->prefix = '';
    }

    public function detach()
    {
        $this->close();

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
        return $this->finished && $this->buffer === '';
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        throw new RuntimeException('Compressed stream is not seekable');
    }

    public function rewind(): void
    {
        throw new RuntimeException('Compressed stream is not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Compressed stream is not writable');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new RuntimeException('Compressed stream is closed');
        }

        if ($length < 0) {
            throw new InvalidArgumentException('Length must be non-negative');
        }

        if ($length === 0) {
            return '';
        }

        while ($this->buffer === '' && !$this->finished) {
            $this->pump();
        }

        if ($this->buffer === '') {
            return '';
        }

        $bufferLength = \strlen($this->buffer);

        if ($length >= $bufferLength) {
            $chunk = $this->buffer;
            $this->buffer = '';
            $this->position += $bufferLength;

            return $chunk;
        }

        $chunk = \substr($this->buffer, 0, $length);
        $this->buffer = \substr($this->buffer, $length);
        $this->position += $length;

        return $chunk;
    }

    public function getContents(): string
    {
        $contents = '';

        while (($chunk = $this->read(65536)) !== '') {
            $contents .= $chunk;
        }

        return $contents;
    }

    public function getMetadata(?string $key = null)
    {
        $metadata = $this->source->getMetadata();

        if (!\is_array($metadata)) {
            $metadata = [];
        }

        if ($key === null) {
            return $metadata;
        }

        return $metadata[$key] ?? null;
    }

    private function pump(): void
    {
        if ($this->sourceFinished) {
            $this->buffer .= $this->encoder->finish();
            $this->finished = true;

            return;
        }

        if ($this->prefix !== '') {
            $chunk = $this->prefix;
            $this->prefix = '';
        } else {
            $chunk = $this->source->read(65536);
        }

        if ($chunk === '') {
            $this->sourceFinished = true;
            $this->buffer .= $this->encoder->finish();
            $this->finished = true;

            return;
        }

        $encoded = $this->encoder->encode($chunk);

        if ($this->buffer === '') {
            $this->buffer = $encoded;
        } else {
            $this->buffer .= $encoded;
        }
    }
}
