<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Renesans\Coroutine\Deferred;
use Renesans\Http\Client\Internal\ResponseBodySource;
use Renesans\Http\Client\Internal\TransportException;

use function Renesans\Coroutine\await;

final class Http2ResponseBodySource implements ResponseBodySource
{
    private bool $closed = false;

    public function __construct(
        private readonly Http2Connection $connection,
        private readonly Http2Stream $stream,
    ) {
    }

    public function getLength(): ?int
    {
        if ($this->stream->noBody) {
            return 0;
        }

        return $this->stream->expectedContentLength;
    }

    public function isComplete(): bool
    {
        if ($this->closed || $this->stream->noBody) {
            return true;
        }

        if ($this->stream->error !== null) {
            return false;
        }

        return $this->stream->availableBodyBytes() === 0 && $this->stream->endStreamReceived;
    }

    public function readChunk(int $maxBytes, bool $wait, ?int $deadline): string
    {
        if ($maxBytes <= 0) {
            return '';
        }

        while (true) {
            if ($this->closed) {
                return '';
            }

            $stream = $this->stream;

            if ($stream->error !== null) {
                throw $stream->error;
            }

            if ($stream->noBody) {
                return '';
            }

            if ($stream->bodyOffset < strlen($stream->bodyBuffer)) {
                $data = $stream->takeBody($maxBytes);

                if ($stream->creditOnRead) {
                    $this->connection->creditStreamData($stream, strlen($data));
                }

                return $data;
            }

            if ($stream->endStreamReceived) {
                return '';
            }

            if (!$wait) {
                return '';
            }

            if ($deadline !== null && $deadline <= hrtime(true)) {
                throw new TransportException('Request timed out', true);
            }

            $deferred = new Deferred($this->connection->getLoop());
            $stream->bodyWaiter = $deferred;

            try {
                $this->connection->awaitFuture($deferred->getFuture(), $deadline);
            } finally {
                if ($stream->bodyWaiter === $deferred) {
                    $stream->bodyWaiter = null;
                }
            }
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->connection->closeResponseStream($this->stream);
    }
}
