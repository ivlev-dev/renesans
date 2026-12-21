<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\StreamInterface;
use Renesans\Coroutine\Deferred;
use RuntimeException;
use Throwable;

final class Http2BodyStream implements StreamInterface
{
    /** @var array<int, array{0: string, 1: int}> */
    private array $chunks = [];

    private int $head = 0;

    private int $unreadBytes = 0;

    private bool $eof = false;

    private bool $closed = false;

    private ?Throwable $error = null;

    /** @var Deferred<mixed>|null */
    private ?Deferred $waiter = null;

    private int $position = 0;

    /** @var (\Closure(int): void)|null */
    private readonly ?\Closure $onConsume;

    /** @var (\Closure(): void)|null */
    private readonly ?\Closure $onWait;

    /**
     * @param (callable(int): void)|null $onConsume
     * @param (callable(): void)|null $onWait
     */
    public function __construct(
        private readonly ?int $size = null,
        ?callable $onConsume = null,
        ?callable $onWait = null,
    ) {
        $this->onConsume = $onConsume === null ? null : \Closure::fromCallable($onConsume);
        $this->onWait = $onWait === null ? null : \Closure::fromCallable($onWait);
    }

    public function push(string $data): void
    {
        if ($data !== '' && !$this->closed) {
            $this->chunks[] = [$data, 0];
            $this->unreadBytes += \strlen($data);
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
        $this->discardBuffered();
        $this->wake();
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
        $this->discardBuffered();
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
        return $this->closed || ($this->eof && $this->unreadBytes === 0 && $this->error === null);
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

    public function getUnreadBytes(): int
    {
        return $this->unreadBytes;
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

            if ($this->unreadBytes > 0) {
                $chunk = $this->chunks[$this->head];
                $first = $chunk[0];
                $offset = $chunk[1];
                $available = \strlen($first) - $offset;
                $take = \min($length, $available);
                $data = ($offset === 0 && $take === \strlen($first))
                    ? $first
                    : \substr($first, $offset, $take);
                $offset += $take;

                if ($offset >= \strlen($first)) {
                    unset($this->chunks[$this->head]);
                    $this->head++;

                    if ($this->chunks === []) {
                        $this->chunks = [];
                        $this->head = 0;
                    } elseif ($this->head >= 64 && $this->head >= \count($this->chunks)) {
                        $this->chunks = \array_values($this->chunks);
                        $this->head = 0;
                    }
                } else {
                    $this->chunks[$this->head][1] = $offset;
                }

                $this->position += \strlen($data);
                $this->unreadBytes -= \strlen($data);
                $this->notifyConsume(\strlen($data));

                return $data;
            }

            if ($this->eof) {
                $this->notifyConsume(0);

                return '';
            }

            $this->notifyWait();
            $this->wait();
        }
    }

    public function drain(): void
    {
        while ($this->read(8192) !== '') {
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
            'eof' => $this->eof && $this->unreadBytes === 0,
            'unread_bytes' => $this->unreadBytes,
            'seekable' => false,
            'stream_type' => 'http2',
            'mode' => 'rb',
        ];

        return $key === null ? $meta : ($meta[$key] ?? null);
    }

    private function discardBuffered(): void
    {
        $unread = $this->unreadBytes;
        $this->unreadBytes = 0;
        $this->chunks = [];
        $this->head = 0;

        if ($unread > 0) {
            $this->notifyConsume($unread);
        }
    }

    private function notifyConsume(int $bytes): void
    {
        if ($this->onConsume !== null) {
            ($this->onConsume)($bytes);
        }
    }

    private function notifyWait(): void
    {
        if ($this->onWait !== null) {
            ($this->onWait)();
        }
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
