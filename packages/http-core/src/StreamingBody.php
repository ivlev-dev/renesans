<?php

declare(strict_types=1);

namespace Renesans\Http;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class StreamingBody implements StreamInterface
{
    private ?StreamInterface $delegate = null;

    /** @var resource|null */
    private mixed $resource = null;

    private ?\Iterator $iterator = null;

    private string $buffer = '';

    private bool $initialized = false;

    private bool $iteratorPending = false;

    private bool $eof = false;

    private bool $closed = false;

    private int $position = 0;

    private mixed $source;

    /**
     * @param StreamInterface|resource|callable|iterable<mixed> $source
     */
    public function __construct(mixed $source)
    {
        if (
            !$source instanceof StreamInterface
            && !\is_resource($source)
            && !\is_callable($source)
            && !$source instanceof \Traversable
        ) {
            throw new InvalidArgumentException('Streaming body source must be a StreamInterface, resource, callable or iterable');
        }

        $this->source = $source;
    }

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->eof = true;
        $this->buffer = '';
        $this->delegate?->close();

        if (\is_resource($this->resource)) {
            \fclose($this->resource);
        }

        $this->resource = null;
    }

    public function detach()
    {
        if ($this->delegate !== null) {
            return $this->delegate->detach();
        }

        $resource = $this->resource;
        $this->resource = null;
        $this->closed = true;
        $this->eof = true;

        return $resource;
    }

    public function getSize(): ?int
    {
        if ($this->delegate !== null) {
            return $this->delegate->getSize();
        }

        if (\is_resource($this->resource)) {
            $meta = \stream_get_meta_data($this->resource);

            if ($meta['seekable']) {
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                $stat = @\fstat($this->resource);

                if ($stat !== false) {
                    return (int) $stat['size'];
                }
            }
        }

        return null;
    }

    public function tell(): int
    {
        if ($this->delegate !== null) {
            return $this->delegate->tell();
        }

        if (\is_resource($this->resource)) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $position = @\ftell($this->resource);

            if ($position === false) {
                throw new RuntimeException('Unable to determine stream position');
            }

            return $position;
        }

        return $this->position;
    }

    public function eof(): bool
    {
        if ($this->closed) {
            return true;
        }

        if ($this->delegate !== null) {
            return $this->delegate->eof();
        }

        if (\is_resource($this->resource)) {
            return \feof($this->resource);
        }

        return $this->eof && $this->buffer === '';
    }

    public function isSeekable(): bool
    {
        if ($this->delegate !== null) {
            return $this->delegate->isSeekable();
        }

        return false;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        if ($this->delegate !== null) {
            $this->delegate->seek($offset, $whence);

            return;
        }

        throw new RuntimeException('Streaming body is not seekable');
    }

    public function rewind(): void
    {
        if ($this->delegate !== null) {
            $this->delegate->rewind();

            return;
        }

        throw new RuntimeException('Streaming body is not seekable');
    }

    public function isWritable(): bool
    {
        if ($this->delegate !== null) {
            return $this->delegate->isWritable();
        }

        return false;
    }

    public function write(string $string): int
    {
        if ($this->delegate !== null) {
            return $this->delegate->write($string);
        }

        throw new RuntimeException('Streaming body is not writable');
    }

    public function isReadable(): bool
    {
        if ($this->closed) {
            return false;
        }

        if ($this->delegate !== null) {
            return $this->delegate->isReadable();
        }

        return true;
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new RuntimeException('Streaming body is closed');
        }

        if ($length < 0) {
            throw new InvalidArgumentException('Length must be non-negative');
        }

        if ($length === 0) {
            return '';
        }

        $this->initialize();

        if ($this->delegate !== null) {
            return $this->delegate->read($length);
        }

        if (\is_resource($this->resource)) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $data = @\fread($this->resource, $length);

            if ($data === false) {
                throw new RuntimeException('Unable to read from streaming body resource');
            }

            return $data;
        }

        if ($this->iterator !== null) {
            $this->fillFromIterator();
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
        if ($this->closed) {
            throw new RuntimeException('Streaming body is closed');
        }

        $this->initialize();

        if ($this->delegate !== null) {
            return $this->delegate->getContents();
        }

        if (\is_resource($this->resource)) {
            $contents = \stream_get_contents($this->resource);

            if ($contents === false) {
                throw new RuntimeException('Unable to read from streaming body resource');
            }

            $this->position += \strlen($contents);

            return $contents;
        }

        $contents = $this->buffer;
        $this->buffer = '';
        $this->position += \strlen($contents);

        while (true) {
            $chunk = $this->read(65536);

            if ($chunk === '') {
                break;
            }

            $contents .= $chunk;
        }

        return $contents;
    }

    public function getMetadata(?string $key = null)
    {
        if ($this->delegate !== null) {
            return $this->delegate->getMetadata($key);
        }

        $meta = [
            'timed_out' => false,
            'blocked' => true,
            'eof' => $this->eof,
            'unread_bytes' => 0,
            'seekable' => false,
            'stream_type' => 'streaming',
            'mode' => 'rb',
        ];

        return $key === null ? $meta : ($meta[$key] ?? null);
    }

    private function initialize(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;

        if ($this->source instanceof StreamInterface) {
            $this->delegate = $this->source;

            return;
        }

        if (\is_resource($this->source)) {
            $this->resource = $this->source;

            return;
        }

        if (\is_callable($this->source)) {
            $result = ($this->source)();

            if ($result instanceof StreamInterface) {
                $this->delegate = $result;

                return;
            }

            if (\is_resource($result)) {
                $this->resource = $result;

                return;
            }

            if ($result instanceof \Traversable) {
                $this->iterator = self::toIterator($result);

                return;
            }

            if ($result === null || $result === false) {
                $this->eof = true;

                return;
            }

            if (\is_string($result)) {
                $this->buffer = $result;
            } elseif (\is_scalar($result) || $result instanceof \Stringable) {
                $this->buffer = (string) $result;
            } else {
                throw new RuntimeException('Streaming body callable returned an unsupported value');
            }

            $this->eof = true;

            return;
        }

        if ($this->source instanceof \Traversable) {
            $this->iterator = self::toIterator($this->source);
        }
    }

    /**
     * @param \Traversable<mixed, mixed> $traversable
     * @return \Iterator<mixed, mixed>
     */
    private static function toIterator(\Traversable $traversable): \Iterator
    {
        if ($traversable instanceof \Iterator) {
            return $traversable;
        }

        if ($traversable instanceof \IteratorAggregate) {
            $iterator = $traversable->getIterator();

            if ($iterator instanceof \Iterator) {
                return $iterator;
            }

            return self::toIterator($iterator);
        }

        throw new InvalidArgumentException('Unable to obtain iterator from traversable streaming body source');
    }

    private function fillFromIterator(): void
    {
        while ($this->buffer === '' && $this->iterator !== null) {
            if ($this->iteratorPending) {
                $this->iterator->next();
                $this->iteratorPending = false;
            }

            if (!$this->iterator->valid()) {
                $this->eof = true;

                return;
            }

            $value = $this->iterator->current();
            $this->iteratorPending = true;

            if ($value instanceof StreamInterface) {
                $value = $value->getContents();
            }

            if ($value === null) {
                continue;
            }

            if (\is_string($value)) {
                if ($value === '') {
                    continue;
                }

                $this->buffer = $value;

                return;
            }

            if (\is_scalar($value) || $value instanceof \Stringable) {
                $string = (string) $value;

                if ($string === '') {
                    continue;
                }

                $this->buffer = $string;

                return;
            }

            throw new RuntimeException('Streaming body iterator must yield strings');
        }
    }
}
