<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\TimeoutException;

final class ResponseBodyStream implements StreamInterface
{
    private string $buffer;

    private int $bufferOffset = 0;

    private int $position = 0;

    private bool $eof = false;

    private bool $closed = false;

    private bool $detached = false;

    public function __construct(
        private readonly ResponseBodySource $source,
        string $prefetched,
        private readonly RequestInterface $request,
        private readonly EventLoop $loop,
        private readonly ?int $deadline,
    ) {
        $this->buffer = $prefetched;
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
        $this->bufferOffset = 0;
        $this->source->close();
    }

    public function detach()
    {
        $this->close();
        $this->detached = true;

        return null;
    }

    public function getSize(): ?int
    {
        return $this->source->getLength();
    }

    public function tell(): int
    {
        $this->assertAttached();

        return $this->position;
    }

    public function eof(): bool
    {
        if ($this->closed) {
            return true;
        }

        return $this->bufferOffset >= strlen($this->buffer) && ($this->eof || $this->source->isComplete());
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('Stream is not seekable');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('Stream is not seekable');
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
        $this->assertAttached();

        if ($length < 0) {
            throw new \InvalidArgumentException('Length must be non-negative');
        }

        if ($length === 0 || $this->closed) {
            return '';
        }

        $buffer = $this->buffer;
        $offset = $this->bufferOffset;
        $available = strlen($buffer) - $offset;

        if ($available > 0) {
            if ($length >= $available) {
                if ($offset === 0) {
                    $data = $buffer;
                    $this->buffer = '';
                } else {
                    $data = substr($buffer, $offset);
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                $this->position += $available;
                $this->updateEof();

                return $data;
            }

            $data = substr($buffer, $offset, $length);
            $this->bufferOffset = $offset + $length;
            $this->position += $length;

            return $data;
        }

        if ($this->source->isComplete()) {
            $this->eof = true;

            return '';
        }

        try {
            $data = $this->pull($length);
        } catch (TransportException $error) {
            $this->fail();
            $message = $error->getMessage();

            if ($error->isTimeout()) {
                throw new TimeoutException($message, $this->request, $error);
            }

            throw new NetworkException($message, $this->request, $error);
        } catch (ProtocolException $error) {
            $this->fail();

            throw new HttpClientException($error->getMessage(), 0, $error);
        }

        if ($data === '') {
            $this->updateEof();

            return '';
        }

        $this->position += strlen($data);
        $this->updateEof();

        return $data;
    }

    private function updateEof(): void
    {
        if ($this->source->isComplete()) {
            $this->eof = true;
        }
    }

    public function getContents(): string
    {
        $this->assertAttached();
        $result = '';

        while (!$this->closed && !$this->eof()) {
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
            'timed_out' => false,
            'blocked' => true,
            'eof' => $this->eof(),
            'wrapper_type' => 'PHP',
            'stream_type' => 'STREAM',
            'mode' => 'r',
            'unread_bytes' => max(0, strlen($this->buffer) - $this->bufferOffset),
            'seekable' => false,
            'uri' => '',
        ];

        if ($key === null) {
            return $metadata;
        }

        return $metadata[$key] ?? null;
    }

    private function pull(int $length): string
    {
        if (Coroutine::getCurrent() !== null) {
            return $this->source->readChunk($length, true, $this->deadline);
        }

        if ($this->loop->isRunning()) {
            throw new NetworkException(
                'Response body cannot be read outside a coroutine while the event loop is running',
                $this->request,
            );
        }

        $deferred = new Deferred($this->loop);

        $coroutine = Coroutine::createOn($this->loop, function () use ($length, $deferred): void {
            try {
                $chunk = $this->source->readChunk($length, true, $this->deadline);

                if (!$deferred->isSettled()) {
                    $deferred->resolve($chunk);
                }
            } catch (\Throwable $error) {
                if (!$deferred->isSettled()) {
                    $deferred->reject($error);
                }
            }

            $this->loop->stop();
        });

        $future = $deferred->getFuture();

        while (!$future->isSettled()) {
            $this->loop->runOnce();

            if ($future->isPending() && $this->loop->isIdle()) {
                if (!$coroutine->isTerminated()) {
                    $coroutine->cancel();
                }

                $error = new NetworkException(
                    'Event loop became idle before response body read completed',
                    $this->request,
                );
                $this->fail();

                if (!$deferred->isSettled()) {
                    $deferred->reject($error);
                }

                throw $error;
            }
        }

        return $future->await();
    }

    private function fail(): void
    {
        $this->eof = true;
        $this->source->close();
    }

    private function assertAttached(): void
    {
        if ($this->closed || $this->detached) {
            throw new \RuntimeException('Stream is detached');
        }
    }
}
