<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2\Internal;

use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2ProtocolException;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;

/**
 * Logical WebTransport stream table, local stream creation and deferred
 * incoming-stream delivery.
 *
 * @internal
 */
final class StreamRegistry
{
    public const int MAX_PENDING_INCOMING_STREAMS = 256;

    public const int MAX_TRACKED_STREAMS = 1024;

    /** @var array<int, Http2WebTransportStream> */
    private array $streams = [];

    /** @var list<Http2WebTransportStream> */
    private array $pendingIncoming = [];

    /** @var list<callable(Http2WebTransportStream): void> */
    private array $streamCallbacks = [];

    /**
     * @param callable(Http2WebTransportStream): void $callback
     */
    public function onStream(callable $callback): void
    {
        $this->streamCallbacks[] = $callback;

        if ($this->pendingIncoming !== []) {
            $streams = $this->pendingIncoming;
            $this->pendingIncoming = [];

            foreach ($streams as $stream) {
                $callback($stream);
            }
        }
    }

    public function create(
        Http2WebTransportSession $session,
        int $streamId,
        int $sessionId,
        bool $remoteInitiated,
        bool $unidirectional,
        int $sendLimit,
        int $recvLimit,
    ): Http2WebTransportStream {
        if ($remoteInitiated) {
            $canRead = true;
            $canWrite = !$unidirectional;
        } else {
            $canRead = !$unidirectional;
            $canWrite = true;
        }

        $stream = new Http2WebTransportStream(
            $session,
            $streamId,
            $sessionId,
            $canRead,
            $canWrite,
            !$remoteInitiated,
            !$unidirectional,
            $sendLimit,
            $recvLimit,
        );
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function get(int $streamId): ?Http2WebTransportStream
    {
        return $this->streams[$streamId] ?? null;
    }

    public function require(int $streamId): Http2WebTransportStream
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            throw new WebTransportHttp2ProtocolException(
                WebTransportHttp2Settings::WT_STREAM_STATE_ERROR,
                'Unknown WebTransport stream: ' . $streamId,
            );
        }

        return $stream;
    }

    public function count(): int
    {
        return \count($this->streams);
    }

    /**
     * @return array<int, Http2WebTransportStream>
     */
    public function all(): array
    {
        return $this->streams;
    }

    /**
     * @return list<Http2WebTransportStream>
     */
    public function pendingIncoming(): array
    {
        return $this->pendingIncoming;
    }

    /**
     * @return list<Http2WebTransportStream>
     */
    public function allWithPending(): array
    {
        $all = [];

        foreach ($this->streams as $stream) {
            $all[\spl_object_id($stream)] = $stream;
        }

        foreach ($this->pendingIncoming as $stream) {
            $all[\spl_object_id($stream)] = $stream;
        }

        return \array_values($all);
    }

    public function registerIncoming(Http2WebTransportStream $stream): void
    {
        if ($this->streamCallbacks === []) {
            if (\count($this->pendingIncoming) >= self::MAX_PENDING_INCOMING_STREAMS) {
                throw new WebTransportHttp2ProtocolException(
                    WebTransportHttp2Settings::WT_ERROR,
                    'WebTransport pending incoming stream limit reached',
                );
            }

            $this->pendingIncoming[] = $stream;

            return;
        }

        foreach ($this->streamCallbacks as $callback) {
            $callback($stream);
        }
    }

    public function removeIfSame(Http2WebTransportStream $stream): bool
    {
        if (($this->streams[$stream->streamId] ?? null) === $stream) {
            unset($this->streams[$stream->streamId]);

            return true;
        }

        return false;
    }

    public function clear(): void
    {
        $this->streams = [];
        $this->pendingIncoming = [];
    }
}
