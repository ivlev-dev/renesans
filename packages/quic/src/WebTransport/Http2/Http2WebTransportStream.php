<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Quic\Http3\Http3Exception;

/**
 * Logical WebTransport stream multiplexed inside WT_STREAM capsules on a
 * single HTTP/2 CONNECT stream (draft-ietf-webtrans-http2-16).
 */
final class Http2WebTransportStream
{
    public const int MAX_PENDING_BYTES = 1_048_576;

    public const int MAX_PENDING_EVENTS = 1024;

    /** @var list<callable(string, bool): void> */
    private array $dataCallbacks = [];

    /** @var list<array{data: string, fin: bool, credit: int}> */
    private array $pendingEvents = [];

    private int $pendingBytes = 0;

    private int $pendingCreditBytes = 0;

    /** @var list<callable(int, int): void> */
    private array $resetCallbacks = [];

    private bool $remoteFinished = false;

    private bool $remoteReset = false;

    private bool $localFinSent = false;

    private bool $localReset = false;

    private ?int $resetErrorCode = null;

    private ?int $resetReliableSize = null;

    private int $sendDataSent = 0;

    private int $recvDataReceived = 0;

    private int $sendMaxStreamData;

    private int $recvMaxStreamData;

    private bool $recvLimitManuallyGranted = false;

    private bool $stopSendingSent = false;

    private bool $stopSendingReceived = false;

    private ?int $blockedSendLimit = null;

    private bool $removedFromSession = false;

    private bool $openedOnTransport = false;

    public function __construct(
        private readonly Http2WebTransportSession $session,
        public readonly int $streamId,
        public readonly int $sessionId,
        private readonly bool $canRead,
        private readonly bool $canWrite,
        public readonly bool $localInitiated,
        public readonly bool $bidirectional,
        int $sendMaxStreamData,
        int $recvMaxStreamData,
    ) {
        $this->sendMaxStreamData = $sendMaxStreamData;
        $this->recvMaxStreamData = $recvMaxStreamData;
    }

    public function id(): int
    {
        return $this->streamId;
    }

    public function canRead(): bool
    {
        return $this->canRead;
    }

    public function canWrite(): bool
    {
        return $this->canWrite;
    }

    public function isLocalInitiated(): bool
    {
        return $this->localInitiated;
    }

    public function isBidirectional(): bool
    {
        return $this->bidirectional;
    }

    public function isRemoteFinished(): bool
    {
        return $this->remoteFinished;
    }

    public function isReset(): bool
    {
        return $this->remoteReset || $this->localReset;
    }

    public function isRemoteReset(): bool
    {
        return $this->remoteReset;
    }

    public function isLocalReset(): bool
    {
        return $this->localReset;
    }

    public function resetErrorCode(): ?int
    {
        return $this->resetErrorCode;
    }

    public function resetReliableSize(): ?int
    {
        return $this->resetReliableSize;
    }

    public function sendMaxStreamData(): int
    {
        return $this->sendMaxStreamData;
    }

    public function receiveMaxStreamData(): int
    {
        return $this->recvMaxStreamData;
    }

    public function sentDataBytes(): int
    {
        return $this->sendDataSent;
    }

    public function receivedDataBytes(): int
    {
        return $this->recvDataReceived;
    }

    public function blockedSendLimit(): ?int
    {
        return $this->blockedSendLimit;
    }

    public function hasSentStopSending(): bool
    {
        return $this->stopSendingSent;
    }

    public function hasReceivedStopSending(): bool
    {
        return $this->stopSendingReceived;
    }

    public function isLocalSendClosed(): bool
    {
        return $this->localFinSent || $this->localReset;
    }

    public function isRemoteSendClosed(): bool
    {
        return $this->remoteFinished || $this->remoteReset;
    }

    public function isClosed(): bool
    {
        $writeClosed = !$this->canWrite || $this->isLocalSendClosed();
        $readClosed = !$this->canRead || $this->isRemoteSendClosed();

        return $writeClosed && $readClosed;
    }

    /**
     * @param callable(int, int): void $callback Receives error code and reliable size.
     */
    public function onReset(callable $callback): self
    {
        $this->resetCallbacks[] = $callback;

        if ($this->remoteReset) {
            $callback($this->resetErrorCode ?? 0, $this->resetReliableSize ?? 0);
        }

        return $this;
    }

    public function markRemoteReset(int $errorCode, int $reliableSize): void
    {
        if ($this->remoteReset) {
            return;
        }

        $this->remoteReset = true;
        $this->remoteFinished = true;
        $this->resetErrorCode = $errorCode;
        $this->resetReliableSize = $reliableSize;
        $this->discardPendingEvents();

        foreach ($this->resetCallbacks as $callback) {
            $callback($errorCode, $reliableSize);
        }

        $this->resetCallbacks = [];
        $this->maybeNotifyClosed();
    }

    /**
     * @internal Releases flow-control credit held by queued data when the
     *           stream is discarded (reset or session close).
     */
    public function discardPendingEvents(): void
    {
        if ($this->pendingEvents === [] && $this->pendingBytes === 0 && $this->pendingCreditBytes === 0) {
            return;
        }

        $creditBytes = $this->pendingCreditBytes;
        $this->pendingEvents = [];
        $this->pendingBytes = 0;
        $this->pendingCreditBytes = 0;

        if ($creditBytes > 0) {
            $this->session->releaseTransportCredit($creditBytes);
        }
    }

    /**
     * @param callable(string, bool): void $callback
     */
    public function onData(callable $callback): self
    {
        $this->dataCallbacks[] = $callback;

        if ($this->pendingEvents !== []) {
            $events = $this->pendingEvents;
            $creditBytes = $this->pendingCreditBytes;
            $this->pendingEvents = [];
            $this->pendingBytes = 0;
            $this->pendingCreditBytes = 0;

            try {
                foreach ($events as $event) {
                    $callback($event['data'], $event['fin']);
                }
            } finally {
                if ($creditBytes > 0) {
                    $this->session->releaseTransportCredit($creditBytes);
                }
            }
        }

        return $this;
    }

    public function write(string $data, bool $fin = false): void
    {
        if (!$this->canWrite) {
            throw new Http3Exception('Cannot write to a peer-initiated read-only WebTransport stream');
        }

        if ($this->isLocalSendClosed()) {
            throw new Http3Exception('WebTransport stream is closed for sending');
        }

        if ($this->session->isClosed()) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if ($data === '' && !$fin) {
            return;
        }

        $length = \strlen($data);

        if ($length > 0) {
            $this->session->assertCanSendStreamData($this, $length);
            $this->session->sendStreamDataCapsules($this->streamId, $data, false);
            $this->sendDataSent += $length;
            $this->session->recordSentStreamData($length);
        }

        if ($fin) {
            $this->session->sendStreamFinCapsule($this->streamId);
            $this->localFinSent = true;
            $this->maybeNotifyClosed();
        }
    }

    public function finish(): void
    {
        $this->write('', true);
    }

    public function reset(int $errorCode = 0): void
    {
        if (!$this->canWrite) {
            throw new Http3Exception('Cannot reset a read-only WebTransport stream');
        }

        if ($this->isLocalSendClosed()) {
            throw new Http3Exception('WebTransport stream is already closed for sending');
        }

        $this->session->assertApplicationErrorCode($errorCode);
        $this->session->sendResetStreamCapsule($this->streamId, $errorCode, $this->sendDataSent);
        $this->localReset = true;
        $this->resetErrorCode ??= $errorCode;
        $this->resetReliableSize ??= $this->sendDataSent;
        $this->maybeNotifyClosed();
    }

    public function stopSending(int $errorCode = 0): void
    {
        if (!$this->canRead) {
            throw new Http3Exception('Cannot stop sending on a stream that is not readable');
        }

        if ($this->stopSendingSent) {
            throw new Http3Exception('STOP_SENDING was already sent for this stream');
        }

        $this->session->assertApplicationErrorCode($errorCode);
        $this->session->sendStopSendingCapsule($this->streamId, $errorCode);
        $this->stopSendingSent = true;
    }

    public function receive(string $data, bool $fin, int $creditBytes = 0): bool
    {
        if (!$this->canRead) {
            return true;
        }

        if ($data === '' && !$fin) {
            return true;
        }

        $length = \strlen($data);
        $this->recvDataReceived += $length;

        if ($this->dataCallbacks === []) {
            if (
                $this->pendingBytes + $length > self::MAX_PENDING_BYTES
                || \count($this->pendingEvents) >= self::MAX_PENDING_EVENTS
            ) {
                throw new Http3Exception('WebTransport stream pending buffer limit exceeded');
            }

            if ($fin) {
                $this->remoteFinished = true;
            }

            $this->pendingEvents[] = [
                'data' => $data,
                'fin' => $fin,
                'credit' => $creditBytes,
            ];
            $this->pendingBytes += $length;
            $this->pendingCreditBytes += $creditBytes;
            $this->maybeNotifyClosed();

            return false;
        }

        if ($fin) {
            $this->remoteFinished = true;
        }

        foreach ($this->dataCallbacks as $callback) {
            $callback($data, $fin);
        }

        $this->maybeNotifyClosed();

        return true;
    }

    public function increaseSendLimit(int $maximumStreamData): void
    {
        $this->sendMaxStreamData = $maximumStreamData;
        $this->blockedSendLimit = null;
    }

    public function grantReceiveLimit(int $maximumStreamData): void
    {
        $this->recvMaxStreamData = $maximumStreamData;
        $this->recvLimitManuallyGranted = true;
    }

    public function applyInitialReceiveLimit(int $limit): void
    {
        if (!$this->recvLimitManuallyGranted) {
            $this->recvMaxStreamData = $limit;
        }
    }

    public function recordBlockedSendLimit(int $limit): void
    {
        $this->blockedSendLimit = $limit;
    }

    public function markStopSendingReceived(int $errorCode): void
    {
        $this->stopSendingReceived = true;

        if ($this->canWrite && !$this->isLocalSendClosed()) {
            $this->session->sendResetStreamCapsule($this->streamId, $errorCode, $this->sendDataSent);
            $this->localReset = true;
            $this->maybeNotifyClosed();
        } else {
            $this->maybeNotifyClosed();
        }
    }

    public function notifySessionStreamClosed(): void
    {
        if ($this->removedFromSession) {
            return;
        }

        $this->removedFromSession = true;
        $this->session->removeStreamIfClosed($this);
    }

    public function isRemovedFromSession(): bool
    {
        return $this->removedFromSession;
    }

    /**
     * @internal True once a WT_STREAM or WT_STREAM_FIN capsule carrying this
     *           stream ID (including an empty opening WT_STREAM) was sent.
     */
    public function isOpenedOnTransport(): bool
    {
        return $this->openedOnTransport;
    }

    /**
     * @internal
     */
    public function markOpenedOnTransport(): void
    {
        $this->openedOnTransport = true;
    }

    private function maybeNotifyClosed(): void
    {
        if ($this->isClosed()) {
            $this->notifySessionStreamClosed();
        }
    }
}
