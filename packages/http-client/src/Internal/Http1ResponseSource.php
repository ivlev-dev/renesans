<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Http\Client\HttpClientOptions;

final class Http1ResponseSource implements ResponseBodySource
{
    private const int STATE_SIZE = 0;

    private const int STATE_DATA = 1;

    private const int STATE_DATA_CRLF = 2;

    private const int STATE_TRAILERS = 3;

    private const int STATE_DONE = 4;

    private string $buffer = '';

    private int $bufferOffset = 0;

    private int $state = self::STATE_SIZE;

    private int $chunkRemaining = 0;

    private int $trailerBytes = 0;

    private int $total = 0;

    private int $remaining;

    private bool $complete = false;

    private bool $finalized = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly Http1ResponseHead $head,
        private readonly HttpClientOptions $options,
        private readonly bool $reusableBase,
        private readonly ConnectionPool $pool,
        private readonly Origin $origin,
    ) {
        $this->remaining = $head->contentLength ?? 0;

        if (
            $head->bodyMode === Http1ResponseHead::BODY_CHUNKED
            || $head->bodyMode === Http1ResponseHead::BODY_CLOSE
            || ($head->bodyMode === Http1ResponseHead::BODY_LENGTH && $this->remaining > 0)
        ) {
            $this->connection->setHoldOpen(true);
        }

        if ($head->bodyMode === Http1ResponseHead::BODY_NONE) {
            $this->finish();
        } elseif ($head->bodyMode === Http1ResponseHead::BODY_LENGTH && $this->remaining === 0) {
            $this->finish();
        }
    }

    public function getLength(): ?int
    {
        if ($this->head->bodyMode === Http1ResponseHead::BODY_NONE) {
            return 0;
        }

        if ($this->head->bodyMode === Http1ResponseHead::BODY_LENGTH) {
            return $this->head->contentLength;
        }

        return null;
    }

    public function isComplete(): bool
    {
        return $this->complete || $this->state === self::STATE_DONE;
    }

    public function readChunk(int $maxBytes, bool $wait, ?int $deadline): string
    {
        if ($this->complete || $this->finalized || $maxBytes <= 0) {
            return '';
        }

        try {
            return match ($this->head->bodyMode) {
                Http1ResponseHead::BODY_LENGTH => $this->readLength($maxBytes, $wait, $deadline),
                Http1ResponseHead::BODY_CHUNKED => $this->readChunked($maxBytes, $wait, $deadline),
                Http1ResponseHead::BODY_CLOSE => $this->readCloseDelimited($maxBytes, $wait, $deadline),
                default => '',
            };
        } catch (\Throwable $error) {
            $this->abort();

            throw $error;
        }
    }

    public function close(): void
    {
        if ($this->complete || $this->finalized) {
            return;
        }

        $this->abort();
    }

    private function readLength(int $maxBytes, bool $wait, ?int $deadline): string
    {
        if ($this->remaining <= 0) {
            $this->finish();

            return '';
        }

        $take = min($maxBytes, $this->remaining);
        $data = $this->connection->readSomeBytes($take, $deadline, $wait);

        if ($data === '') {
            if ($this->connection->isClosed() || $this->connection->isEof()) {
                throw new TransportException('Connection closed before reading response body');
            }

            return '';
        }

        $length = strlen($data);
        $this->remaining -= $length;
        $this->total += $length;

        if ($this->remaining === 0) {
            $this->finish();
        }

        return $data;
    }

    private function readChunked(int $maxBytes, bool $wait, ?int $deadline): string
    {
        $output = '';

        while (strlen($output) < $maxBytes) {
            $pullWait = $wait && $output === '';
            $bufferLength = strlen($this->buffer);
            $available = $bufferLength - $this->bufferOffset;

            if ($this->state === self::STATE_DONE) {
                $this->finish();

                break;
            }

            if ($this->state === self::STATE_SIZE) {
                $position = $available > 0
                    ? strpos($this->buffer, "\r\n", $this->bufferOffset)
                    : false;

                if ($position === false) {
                    if (!$this->pullChunkedData($pullWait, $deadline)) {
                        return $output;
                    }

                    continue;
                }

                $line = $position === $this->bufferOffset
                    ? ''
                    : substr($this->buffer, $this->bufferOffset, $position - $this->bufferOffset);
                $this->bufferOffset = $position + 2;

                if ($this->bufferOffset >= $bufferLength) {
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                $semicolon = strpos($line, ';');
                $sizePart = trim($semicolon === false ? $line : substr($line, 0, $semicolon));

                if ($sizePart === '' || !ctype_xdigit($sizePart) || strlen($sizePart) > 12) {
                    throw new ProtocolException('Malformed chunk size');
                }

                $size = (int) hexdec($sizePart);

                if ($size === 0) {
                    $this->state = self::STATE_TRAILERS;

                    continue;
                }

                if ($size > $this->options->maxResponseBytes - $this->total) {
                    throw new ProtocolException('Response body size limit exceeded');
                }

                $this->chunkRemaining = $size;
                $this->state = self::STATE_DATA;

                continue;
            }

            if ($this->state === self::STATE_TRAILERS) {
                $position = $available > 0
                    ? strpos($this->buffer, "\r\n", $this->bufferOffset)
                    : false;

                if ($position === false) {
                    if (!$this->pullChunkedData($pullWait, $deadline)) {
                        return $output;
                    }

                    continue;
                }

                $lineLength = $position - $this->bufferOffset;
                $line = $lineLength === 0
                    ? ''
                    : substr($this->buffer, $this->bufferOffset, $lineLength);
                $this->bufferOffset = $position + 2;

                if ($this->bufferOffset >= $bufferLength) {
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                $this->trailerBytes += $lineLength + 2;

                if ($this->trailerBytes > $this->options->maxHeaderBytes) {
                    throw new ProtocolException('Response trailer size limit exceeded');
                }

                if ($line === '') {
                    $this->state = self::STATE_DONE;
                    $this->finish();

                    break;
                }

                continue;
            }

            if ($this->state === self::STATE_DATA) {
                if ($available <= 0) {
                    if (!$this->pullChunkedData($pullWait, $deadline)) {
                        return $output;
                    }

                    continue;
                }

                $take = min($maxBytes - strlen($output), $this->chunkRemaining, $available);

                if ($take <= 0) {
                    break;
                }

                $output .= substr($this->buffer, $this->bufferOffset, $take);
                $this->bufferOffset += $take;
                $this->chunkRemaining -= $take;
                $this->total += $take;

                if ($this->bufferOffset >= $bufferLength) {
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                if ($this->chunkRemaining === 0) {
                    $this->state = self::STATE_DATA_CRLF;
                }

                continue;
            }

            if ($available < 2) {
                if (!$this->pullChunkedData($pullWait, $deadline)) {
                    return $output;
                }

                continue;
            }

            if ($this->buffer[$this->bufferOffset] !== "\r" || $this->buffer[$this->bufferOffset + 1] !== "\n") {
                throw new ProtocolException('Malformed chunk terminator');
            }

            $this->bufferOffset += 2;

            if ($this->bufferOffset >= $bufferLength) {
                $this->buffer = '';
                $this->bufferOffset = 0;
            }

            $this->state = self::STATE_SIZE;
        }

        return $output;
    }

    private function pullChunkedData(bool $wait, ?int $deadline): bool
    {
        $data = $this->connection->readSomeBytes(65536, $deadline, $wait);

        if ($data === '') {
            if ($this->connection->isClosed() || $this->connection->isEof()) {
                throw new TransportException('Connection closed while reading chunked body');
            }

            return false;
        }

        if ($this->bufferOffset > 0) {
            $this->buffer = substr($this->buffer, $this->bufferOffset);
            $this->bufferOffset = 0;
        }

        $this->buffer .= $data;

        return true;
    }

    private function readCloseDelimited(int $maxBytes, bool $wait, ?int $deadline): string
    {
        $data = $this->connection->readSomeBytes(min($maxBytes, 65536), $deadline, $wait);

        if ($data === '') {
            if ($this->connection->isClosed() || $this->connection->isEof()) {
                $this->finish(false);

                return '';
            }

            return '';
        }

        $this->total += strlen($data);

        if ($this->total > $this->options->maxResponseBytes) {
            throw new ProtocolException('Response body size limit exceeded');
        }

        return $data;
    }

    private function finish(bool $reusable = true): void
    {
        if ($this->finalized) {
            return;
        }

        $this->finalized = true;
        $this->complete = true;
        $this->connection->setHoldOpen(false);

        if (
            $reusable
            && $this->reusableBase
            && !$this->connection->isClosed()
            && !$this->connection->isEof()
            && !$this->connection->hasBufferedData()
        ) {
            $this->pool->release($this->origin, $this->connection);

            return;
        }

        $this->pool->discard($this->origin, $this->connection);
    }

    private function abort(): void
    {
        if ($this->finalized) {
            return;
        }

        $this->finalized = true;
        $this->complete = true;
        $this->connection->setHoldOpen(false);
        $this->pool->discard($this->origin, $this->connection);
    }
}
