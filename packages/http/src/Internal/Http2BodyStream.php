<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\StreamInterface;
use Renesans\Coroutine\Deferred;
use RuntimeException;
use Throwable;

final class Http2BodyStream implements StreamInterface
{
    /** @var list<array{0: string, 1: int}> */
    private array $chunks = [];

    private bool $eof = false;

    private bool $closed = false;

    private ?Throwable $error = null;

    /** @var Deferred<mixed>|null */
    private ?Deferred $waiter = null;

    private int $position = 0;

    public function __construct(
        private readonly ?int $size = null,
    ) {
    }

    public function push(string $data): void
    {
        if ($data !== '') {
            $this->chunks[] = [$data, 0];
        }

        $this->wake();
    }

    public function finish(): void
    {
        $this->eof = true;
        $this->wake();
    }

    public function fail(Throwable $error): void
    {
        if ($this->error === null) {
            $this->error = $error;
        }

        $this->eof = true;
        $this->chunks = [];
        $this->wake();
    }

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
        $this->closed = true;
        $this->eof = true;
        $this->chunks = [];
        $this->wake();
    }

    public function detach()
    {
        $this->close();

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
        return $this->closed || ($this->eof && $this->chunks === [] && $this->error === null);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        throw new RuntimeException('Streaming HTTP/2 request body is not seekable');
    }

    public function rewind(): void
    {
        throw new RuntimeException('Streaming HTTP/2 request body is not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Streaming HTTP/2 request body is not writable');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new RuntimeException('Streaming HTTP/2 request body is closed');
        }

        if ($length < 0) {
            throw new \InvalidArgumentException('Length must be non-negative');
        }

        if ($length === 0) {
            return '';
        }

        while (true) {
            if ($this->error !== null) {
                throw $this->error;
            }

            if ($this->chunks !== []) {
                $first = $this->chunks[0][0];
                $offset = $this->chunks[0][1];
                $available = \strlen($first) - $offset;
                $take = \min($length, $available);
                $data = \substr($first, $offset, $take);
                $offset += $take;

                if ($offset >= \strlen($first)) {
                    \array_shift($this->chunks);
                } else {
                    $this->chunks[0][1] = $offset;
                }

                $this->position += \strlen($data);

                return $data;
            }

            if ($this->eof) {
                return '';
            }

            $this->wait();
        }
    }

    public function getContents(): string
    {
        $contents = '';

        while (true) {
            $chunk = $this->read(8192);

            if ($chunk === '') {
                break;
            }

            $contents .= $chunk;
        }

        return $contents;
    }

    public function getMetadata(?string $key = null)
    {
        $meta = [
            'timed_out' => false,
            'blocked' => true,
            'eof' => $this->eof && $this->chunks === [],
            'unread_bytes' => 0,
            'seekable' => false,
            'stream_type' => 'http2',
            'mode' => 'rb',
        ];

        return $key === null ? $meta : ($meta[$key] ?? null);
    }

    private function wait(): void
    {
        $deferred = new Deferred();
        $this->waiter = $deferred;

        try {
            $deferred->getFuture()->await();
        } finally {
            if ($this->waiter === $deferred) {
                $this->waiter = null;
            }
        }
    }

    private function wake(): void
    {
        $waiter = $this->waiter;

        if ($waiter !== null && !$waiter->isSettled()) {
            $this->waiter = null;
            $waiter->resolve(null);
        }
    }
}
