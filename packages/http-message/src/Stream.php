<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

final class Stream implements StreamInterface
{
    /**
     * @var resource|null
     */
    private $resource;

    private ?string $stringContent = null;

    private int $stringPosition = 0;

    private bool $seekable = false;

    private bool $readable = false;

    private bool $writable = false;

    private ?int $size = null;

    /**
     * @param resource|string $stream
     */
    public function __construct(mixed $stream = '')
    {
        if (is_string($stream)) {
            $this->stringContent = $stream;
            $this->seekable = true;
            $this->readable = true;
            $this->writable = true;
            $this->size = strlen($stream);
            $this->resource = null;

            return;
        }

        if (is_resource($stream) && get_resource_type($stream) === 'stream') {
            $this->resource = $stream;
        } else {
            throw new InvalidArgumentException('Stream must be a string or a stream resource');
        }

        $this->applyMetadata();
    }

    private function applyMetadata(): void
    {
        if ($this->resource === null) {
            $this->seekable = false;
            $this->readable = false;
            $this->writable = false;
            $this->size = null;

            return;
        }

        $meta = stream_get_meta_data($this->resource);
        $mode = $meta['mode'];
        $type = $meta['stream_type'];

        $this->seekable = (bool) $meta['seekable'];
        $this->readable = str_contains($mode, 'r') || str_contains($mode, '+');
        $this->writable = str_contains($mode, 'w')
            || str_contains($mode, 'a')
            || str_contains($mode, 'x')
            || str_contains($mode, 'c')
            || str_contains($mode, '+');

        $isSocket = str_contains($type, 'socket');
        if ($isSocket) {
            $this->size = null;

            return;
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $stat = @fstat($this->resource);
        if ($stat === false) {
            $this->size = null;

            return;
        }

        if ($type === 'pipe') {
            $this->size = null;

            return;
        }

        $this->size = (int) $stat['size'];
    }

    public function __toString(): string
    {
        if ($this->stringContent !== null) {
            return $this->stringContent;
        }

        if ($this->resource === null || !$this->readable) {
            return '';
        }

        try {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if ($this->seekable) {
                @rewind($this->resource);
            }

            $contents = stream_get_contents($this->resource);

            return $contents === false ? '' : $contents;
        } catch (Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        if ($this->stringContent !== null) {
            $this->stringContent = null;
            $this->stringPosition = 0;
        }

        if ($this->resource !== null) {
            if (is_resource($this->resource)) {
                fclose($this->resource);
            }
            $this->resource = null;
        }

        $this->seekable = false;
        $this->readable = false;
        $this->writable = false;
        $this->size = null;
    }

    public function detach()
    {
        if ($this->stringContent !== null) {
            $this->stringContent = null;
            $this->stringPosition = 0;
            $this->seekable = false;
            $this->readable = false;
            $this->writable = false;
            $this->size = null;

            return null;
        }

        $resource = $this->resource;
        $this->resource = null;
        $this->seekable = false;
        $this->readable = false;
        $this->writable = false;
        $this->size = null;

        return $resource;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function tell(): int
    {
        $this->assertAttached();

        if ($this->stringContent !== null) {
            return $this->stringPosition;
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $position = @ftell($this->requireResource());
        if ($position === false) {
            throw new RuntimeException('Unable to determine stream position');
        }

        return $position;
    }

    public function eof(): bool
    {
        if ($this->stringContent !== null) {
            return $this->stringPosition >= ($this->size ?? strlen($this->stringContent));
        }

        if ($this->resource === null) {
            return true;
        }

        return feof($this->resource);
    }

    public function isSeekable(): bool
    {
        return $this->seekable;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->assertAttached();

        if (!$this->seekable) {
            throw new RuntimeException('Stream is not seekable');
        }

        if ($this->stringContent !== null) {
            $length = strlen($this->stringContent);
            $position = match ($whence) {
                SEEK_SET => $offset,
                SEEK_CUR => $this->stringPosition + $offset,
                SEEK_END => $length + $offset,
                default => throw new RuntimeException('Invalid seek whence'),
            };

            if ($position < 0) {
                throw new RuntimeException('Unable to seek in stream');
            }

            $this->stringPosition = $position;

            return;
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        if (@fseek($this->requireResource(), $offset, $whence) !== 0) {
            throw new RuntimeException('Unable to seek in stream');
        }
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return $this->writable;
    }

    public function write(string $string): int
    {
        if ($this->stringContent !== null) {
            if (!$this->writable) {
                throw new RuntimeException('Stream is not writable');
            }

            $writeLength = strlen($string);

            if ($writeLength === 0) {
                return 0;
            }

            $current = $this->stringContent;
            $currentLength = strlen($current);
            $position = $this->stringPosition;

            if ($position > $currentLength) {
                $current .= str_repeat("\0", $position - $currentLength);
                $currentLength = $position;
            }

            $end = $position + $writeLength;

            if ($position === $currentLength) {
                $current .= $string;
            } elseif ($end <= $currentLength) {
                $current = substr($current, 0, $position) . $string . substr($current, $end);
            } else {
                $current = substr($current, 0, $position) . $string;
            }

            $this->stringContent = $current;
            $this->stringPosition = $end;
            $this->size = strlen($current);

            return $writeLength;
        }

        $this->assertAttached();

        if (!$this->writable) {
            throw new RuntimeException('Stream is not writable');
        }

        $resource = $this->requireResource();
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $written = @fwrite($resource, $string);
        if ($written === false) {
            throw new RuntimeException('Unable to write to stream');
        }

        if ($this->size !== null) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $stat = @fstat($resource);
            if ($stat !== false) {
                $this->size = (int) $stat['size'];
            } else {
                $this->size = null;
            }
        }

        return $written;
    }

    public function isReadable(): bool
    {
        return $this->readable;
    }

    public function read(int $length): string
    {
        if ($this->stringContent !== null) {
            if (!$this->readable) {
                throw new RuntimeException('Stream is not readable');
            }

            if ($length < 0) {
                throw new InvalidArgumentException('Length must be non-negative');
            }

            if ($length === 0) {
                return '';
            }

            $remaining = strlen($this->stringContent) - $this->stringPosition;

            if ($remaining <= 0) {
                return '';
            }

            $take = $length < $remaining ? $length : $remaining;
            $data = substr($this->stringContent, $this->stringPosition, $take);
            $this->stringPosition += $take;

            return $data;
        }

        $this->assertAttached();

        if (!$this->readable) {
            throw new RuntimeException('Stream is not readable');
        }

        if ($length < 0) {
            throw new InvalidArgumentException('Length must be non-negative');
        }

        if ($length === 0) {
            return '';
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $data = @fread($this->requireResource(), $length);
        if ($data === false) {
            throw new RuntimeException('Unable to read from stream');
        }

        return $data;
    }

    public function getContents(): string
    {
        if ($this->stringContent !== null) {
            if (!$this->readable) {
                throw new RuntimeException('Stream is not readable');
            }

            $content = $this->stringContent;
            $position = $this->stringPosition;

            if ($position === 0) {
                $this->stringPosition = strlen($content);

                return $content;
            }

            $this->stringPosition = strlen($content);

            return substr($content, $position);
        }

        $this->assertAttached();

        if (!$this->readable) {
            throw new RuntimeException('Stream is not readable');
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $contents = @stream_get_contents($this->requireResource());
        if ($contents === false) {
            throw new RuntimeException('Unable to read stream contents');
        }

        return $contents;
    }

    public function getMetadata(?string $key = null)
    {
        if ($this->stringContent !== null) {
            $meta = [
                'timed_out' => false,
                'blocked' => true,
                'eof' => $this->stringPosition >= strlen($this->stringContent),
                'wrapper_type' => 'PHP',
                'stream_type' => 'MEMORY',
                'mode' => 'r+b',
                'unread_bytes' => 0,
                'seekable' => true,
                'uri' => 'php://temp',
            ];

            return $key === null ? $meta : ($meta[$key] ?? null);
        }

        if ($this->resource === null) {
            return $key === null ? [] : null;
        }

        $meta = stream_get_meta_data($this->resource);
        if ($key === null) {
            return $meta;
        }

        return $meta[$key] ?? null;
    }

    private function assertAttached(): void
    {
        if ($this->resource === null && $this->stringContent === null) {
            throw new RuntimeException('Stream is detached');
        }
    }

    /**
     * @return resource
     */
    private function requireResource(): mixed
    {
        $resource = $this->resource;
        if ($resource === null) {
            throw new RuntimeException('Stream is detached');
        }

        return $resource;
    }
}
