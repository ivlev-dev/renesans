<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests\Support;

use Psr\Http\Message\StreamInterface;

final class StreamingTestBody implements StreamInterface
{
    private ?\Iterator $iterator = null;

    private string $buffer = '';

    private int $position = 0;

    private bool $closed = false;

    private bool $detached = false;

    private ?string $fullContent = null;

    private int $fullOffset = 0;

    public function __construct(
        private readonly mixed $source,
        private readonly ?int $size = null,
        private readonly bool $seekable = false,
    ) {
        if ($seekable) {
            if (is_string($source)) {
                $this->fullContent = $source;
            } else {
                if (is_callable($source)) {
                    $generator = $source();
                } else {
                    $generator = $source;
                }

                $content = '';

                foreach ($generator as $chunk) {
                    $content .= (string) $chunk;
                }

                $this->fullContent = $content;
            }
        }
    }

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
        $this->closed = true;
        $this->buffer = '';
        $this->iterator = null;
    }

    public function detach()
    {
        $this->close();
        $this->detached = true;

        return null;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        if ($this->closed) {
            return true;
        }

        if ($this->fullContent !== null) {
            return $this->fullOffset >= strlen($this->fullContent);
        }

        return $this->buffer === '' && ($this->iterator === null || !$this->ensureIterator()->valid());
    }

    public function isSeekable(): bool
    {
        return $this->seekable;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if (!$this->seekable || $this->fullContent === null) {
            throw new \RuntimeException('Stream is not seekable');
        }

        if ($whence === SEEK_SET) {
            $this->fullOffset = $offset;
        } elseif ($whence === SEEK_CUR) {
            $this->fullOffset += $offset;
        } elseif ($whence === SEEK_END) {
            $this->fullOffset = strlen($this->fullContent) + $offset;
        } else {
            throw new \RuntimeException('Invalid seek whence');
        }

        if ($this->fullOffset < 0) {
            throw new \RuntimeException('Unable to seek');
        }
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
        throw new \RuntimeException('Stream is not writable');
    }

    public function isReadable(): bool
    {
        return !$this->closed && !$this->detached;
    }

    public function read(int $length): string
    {
        if ($length < 0) {
            throw new \InvalidArgumentException('Length must be non-negative');
        }

        if ($length === 0 || $this->closed) {
            return '';
        }

        if ($this->fullContent !== null) {
            $chunk = substr($this->fullContent, $this->fullOffset, $length);
            $this->fullOffset += strlen($chunk);
            $this->position += strlen($chunk);

            return $chunk;
        }

        while (strlen($this->buffer) < $length) {
            $iterator = $this->ensureIterator();

            if (!$iterator->valid()) {
                break;
            }

            $value = $iterator->current();
            $iterator->next();

            if (!is_string($value)) {
                throw new \RuntimeException('Stream body chunks must be strings');
            }

            $this->buffer .= $value;
        }

        $chunk = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($chunk));
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $result = '';

        while (!$this->eof()) {
            $chunk = $this->read(65536);

            if ($chunk === '') {
                break;
            }

            $result .= $chunk;
        }

        return $result;
    }

    public function getMetadata(?string $key = null)
    {
        $metadata = [
            'seekable' => $this->seekable,
            'eof' => $this->eof(),
        ];

        if ($key === null) {
            return $metadata;
        }

        return $metadata[$key] ?? null;
    }

    private function ensureIterator(): \Iterator
    {
        if ($this->iterator !== null) {
            return $this->iterator;
        }

        $source = $this->source;

        if (is_callable($source)) {
            $source = $source();
        }

        if (is_string($source)) {
            $this->iterator = new \ArrayIterator([$source]);
        } elseif ($source instanceof \Iterator) {
            $this->iterator = $source;
        } elseif ($source instanceof \IteratorAggregate) {
            $iterator = $source->getIterator();
            $this->iterator = $iterator instanceof \Iterator ? $iterator : new \IteratorIterator($iterator);
        } elseif ($source instanceof \Traversable) {
            $this->iterator = new \IteratorIterator($source);
        } else {
            throw new \RuntimeException('Unsupported stream body source');
        }

        return $this->iterator;
    }
}
