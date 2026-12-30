<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3\Internal;

use Renesans\Quic\Http3\Http3ErrorCode;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Priority;
use Renesans\Quic\Http3\Http3Push;

/**
 * HTTP/3 server-push state machine: push IDs, promised requests and response streams.
 *
 * @internal
 */
final class Http3PushManager
{
    private const int MAX_PENDING_PUSH_STREAMS = 256;
    private const int MAX_PENDING_PUSH_BYTES = 1_048_576;

    /** @var array<int, Http3Push> Push ID => push state. */
    private array $pushes = [];

    /** @var array<int, int> Push stream ID => push ID. */
    private array $pushStreams = [];

    /** @var array<int, int> Push ID => push stream ID. */
    private array $pushStreamIds = [];

    /** @var array<int, array{streamId: int, data: string, fin: bool}> Push ID => early stream data before PUSH_PROMISE. */
    private array $pendingPushStreams = [];

    /** @var list<callable(Http3Push): void> */
    private array $pushPromiseCallbacks = [];

    /** @var list<callable(Http3Push): void> */
    private array $pushCallbacks = [];

    private int $nextPushId = 0;

    private ?int $peerMaxPushId = null;

    private int $localMaxPushId;

    private bool $sentMaxPushId = false;

    public function __construct(int $defaultMaxPushId = 100)
    {
        $this->localMaxPushId = $defaultMaxPushId;
    }

    public function push(int $pushId): ?Http3Push
    {
        return $this->pushes[$pushId] ?? null;
    }

    /**
     * @return array<int, Http3Push>
     */
    public function pushes(): array
    {
        return $this->pushes;
    }

    public function nextPushId(): int
    {
        return $this->nextPushId;
    }

    public function peerMaxPushId(): ?int
    {
        return $this->peerMaxPushId;
    }

    public function localMaxPushId(): int
    {
        return $this->localMaxPushId;
    }

    public function canSendPush(): bool
    {
        return $this->peerMaxPushId !== null && $this->nextPushId <= $this->peerMaxPushId;
    }

    public function allocatePushId(): int
    {
        return $this->nextPushId++;
    }

    public function markLocalMaxPushId(int $maxPushId): void
    {
        $this->localMaxPushId = $maxPushId;
        $this->sentMaxPushId = true;
    }

    public function hasSentMaxPushId(): bool
    {
        return $this->sentMaxPushId;
    }

    public function setPeerMaxPushId(int $maxPushId): void
    {
        $this->peerMaxPushId = $maxPushId;
    }

    /**
     * @param callable(Http3Push): void $callback
     */
    public function onPushPromise(callable $callback): void
    {
        $this->pushPromiseCallbacks[] = $callback;

        foreach ($this->pushes as $push) {
            if ($push->promiseReceived && !$push->cancelled) {
                $callback($push);
            }
        }
    }

    /**
     * @param callable(Http3Push): void $callback
     */
    public function onPush(callable $callback): void
    {
        $this->pushCallbacks[] = $callback;

        foreach ($this->pushes as $push) {
            if ($push->headersReceived && !$push->cancelled) {
                $callback($push);
            }
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $promiseHeaders
     * @param list<array{0: string, 1: string}> $responseHeaders
     */
    public function recordOutgoingPush(
        int $pushId,
        int $requestStreamId,
        string $method,
        string $path,
        string $authority,
        string $scheme,
        array $promiseHeaders,
        Http3Priority $priority,
        int $pushStreamId,
        int $status,
        array $responseHeaders,
        string $body,
        bool $fin,
    ): void {
        $push = new Http3Push(
            $pushId,
            $requestStreamId,
            $method,
            $path,
            $authority,
            $scheme,
            $promiseHeaders,
            $priority,
        );
        $push->promiseReceived = true;
        $push->streamId = $pushStreamId;
        $push->status = $status;
        $push->responseHeaders = $responseHeaders;
        $push->body = $body;
        $push->finished = $fin;
        $this->pushes[$pushId] = $push;
        $this->pushStreams[$pushStreamId] = $pushId;
        $this->pushStreamIds[$pushId] = $pushStreamId;
    }

    public function markClientCancelled(int $pushId, int $errorCode): ?int
    {
        $push = $this->pushes[$pushId] ?? null;

        if ($push === null) {
            return null;
        }

        $push->cancelled = true;
        $push->cancelErrorCode = $errorCode;

        return $push->streamId;
    }

    public function markServerPushCancelled(int $pushId, int $errorCode): ?int
    {
        $push = $this->pushes[$pushId] ?? null;

        if ($push === null) {
            throw new Http3Exception('CANCEL_PUSH references an unknown push ID');
        }

        if (!$push->cancelled) {
            $push->cancelled = true;
            $push->cancelErrorCode = $errorCode;
        }

        return $push->streamId ?? $this->pushStreamIds[$pushId] ?? null;
    }

    public function pushIdForStream(int $streamId): ?int
    {
        return $this->pushStreams[$streamId] ?? null;
    }

    public function pushStreamId(int $pushId): ?int
    {
        return $this->pushStreamIds[$pushId] ?? null;
    }

    public function registerPushStream(int $streamId, int $pushId): void
    {
        if (isset($this->pushStreamIds[$pushId]) && $this->pushStreamIds[$pushId] !== $streamId) {
            throw new Http3Exception('Duplicate HTTP/3 push stream');
        }

        $this->pushStreams[$streamId] = $pushId;
        $this->pushStreamIds[$pushId] = $streamId;
    }

    public function markStreamPushCancelled(int $streamId, int $errorCode): void
    {
        $pushId = $this->pushStreams[$streamId] ?? null;

        if ($pushId !== null && isset($this->pushes[$pushId])) {
            $this->pushes[$pushId]->cancelled = true;
            $this->pushes[$pushId]->cancelErrorCode = $errorCode;
        }
    }

    public function isPushIdPromised(int $pushId): bool
    {
        $existing = $this->pushes[$pushId] ?? null;

        return $existing !== null && $existing->promiseReceived;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array{streamId: int, pushId: int, data: string, fin: bool}|null
     */
    public function applyPushPromise(int $requestStreamId, int $pushId, array $headers): ?array
    {
        if ($this->isPushIdPromised($pushId)) {
            throw new Http3Exception('Duplicate HTTP/3 push ID');
        }

        $validated = Http3HeaderValidator::validatePushPromiseHeaders($headers, $requestStreamId);
        $pseudo = $validated['pseudo'];
        $regular = $validated['regular'];
        $priority = Http3HeaderSupport::priorityFromPairs($regular) ?? Http3Priority::default();

        if ($this->nextPushId <= $pushId) {
            $this->nextPushId = $pushId + 1;
        }

        $push = new Http3Push(
            $pushId,
            $requestStreamId,
            $pseudo[':method'],
            $pseudo[':path'],
            $pseudo[':authority'],
            $pseudo[':scheme'],
            $regular,
            $priority,
        );
        $push->promiseReceived = true;
        $this->pushes[$pushId] = $push;

        foreach ($this->pushPromiseCallbacks as $callback) {
            $callback($push);
        }

        if (!isset($this->pendingPushStreams[$pushId])) {
            return null;
        }

        $pending = $this->pendingPushStreams[$pushId];
        unset($this->pendingPushStreams[$pushId]);

        return [
            'streamId' => $pending['streamId'],
            'pushId' => $pushId,
            'data' => $pending['data'],
            'fin' => $pending['fin'],
        ];
    }

    public function bufferPendingPushStream(int $streamId, int $pushId, string $data, bool $fin): void
    {
        $existing = $this->pendingPushStreams[$pushId] ?? null;

        if ($existing !== null && $existing['streamId'] !== $streamId) {
            throw new Http3Exception('Push ID used by multiple HTTP/3 push streams', 0, null, Http3ErrorCode::H3_ID_ERROR);
        }

        if ($existing === null && \count($this->pendingPushStreams) >= self::MAX_PENDING_PUSH_STREAMS) {
            throw new Http3Exception('Too many pending HTTP/3 push streams', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD);
        }

        $currentBytes = $existing === null ? 0 : \strlen($existing['data']);

        if ($currentBytes + \strlen($data) > self::MAX_PENDING_PUSH_BYTES) {
            throw new Http3Exception('Pending HTTP/3 push stream buffer limit exceeded', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD);
        }

        $pending = $existing ?? [
            'streamId' => $streamId,
            'data' => '',
            'fin' => false,
        ];
        $pending['data'] .= $data;
        $pending['fin'] = $pending['fin'] || $fin;
        $this->pendingPushStreams[$pushId] = $pending;
    }

    public function bindPushStream(int $streamId, int $pushId): ?Http3Push
    {
        $push = $this->pushes[$pushId] ?? null;

        if ($push === null || !$push->promiseReceived || $push->cancelled) {
            return null;
        }

        if ($push->streamId === null) {
            $push->streamId = $streamId;
        } elseif ($push->streamId !== $streamId) {
            throw new Http3Exception('Push ID used by multiple HTTP/3 push streams');
        }

        $this->pushStreams[$streamId] = $pushId;
        $this->pushStreamIds[$pushId] = $streamId;

        return $push;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function applyPushHeaders(int $pushId, array $headers): void
    {
        $push = $this->pushes[$pushId] ?? null;

        if ($push === null || $push->cancelled) {
            return;
        }

        $streamId = $push->streamId ?? $push->requestStreamId;

        if ($push->headersReceived) {
            Http3HeaderValidator::validateTrailers($headers, $streamId);
            $push->trailers = $headers;

            return;
        }

        $validated = Http3HeaderValidator::validateResponseHeaders($headers, $streamId);
        $status = (int) ($validated['pseudo'][':status'] ?? '0');

        if ($status < 200) {
            if ($status < 100 || $status === 101) {
                throw new Http3Exception('HTTP/3 push response has no valid :status', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            return;
        }

        $push->status = $status;
        $push->responseHeaders = $validated['regular'];
        $push->headersReceived = true;

        foreach ($this->pushCallbacks as $callback) {
            $callback($push);
        }
    }
}
