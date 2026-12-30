<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\MaxDataFrame;
use Renesans\Quic\Frame\MaxStreamDataFrame;
use Renesans\Quic\Frame\MaxStreamsFrame;
use Renesans\Quic\Frame\ResetStreamAtFrame;
use Renesans\Quic\Frame\ResetStreamFrame;
use Renesans\Quic\Frame\StopSendingFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\QuicException;
use Renesans\Quic\Transport\TransportParameters;

/**
 * Stream lifecycle, reassembly and flow-control state for a QUIC connection.
 *
 * @internal
 */
final class ConnectionStreamState
{
    private const int ERROR_FLOW_CONTROL = 0x03;
    private const int ERROR_STREAM_STATE = 0x05;
    private const int ERROR_FINAL_SIZE = 0x06;
    private const int DEFAULT_MAX_BUFFERED_STREAM_BYTES = 1_048_576;
    private const int DEFAULT_MAX_RECEIVE_STREAMS = 512;
    private const int DEFAULT_MAX_PENDING_CHUNKS = 1024;

    /** @var array<int, array{buffer: ReassemblyBufferState, fin: bool, finReceived: bool, finalSize: ?int}> */
    private array $receiveStreams = [];

    /** @var array<int, true> */
    private array $closedReceiveStreams = [];

    private int $bufferedStreamBytes = 0;

    /** @var array<int, int> */
    private array $sendStreamOffsets = [];

    private bool $sendLimitsInitialized = false;

    private ?TransportParameters $peerParameters = null;

    private ?int $peerMaxData = null;

    /** @var array<int, int> */
    private array $peerStreamMaxData = [];

    private ?int $peerMaxStreamsBidi = null;

    private ?int $peerMaxStreamsUni = null;

    private int $sendTotalStreamBytes = 0;

    private bool $receiveLimitsInitialized = false;

    private ?TransportParameters $localParameters = null;

    private int $localMaxData = 0;

    private int $localTotalReceived = 0;

    /** @var array<int, int> */
    private array $localStreamReceiveMax = [];

    private ?int $pendingMaxData = null;

    /** @var array<int, int> */
    private array $pendingMaxStreamData = [];

    /** @var array<int, int> */
    private array $resetStreams = [];

    /** @var array<int, int|null> */
    private array $resetReliableSizes = [];

    /** @var array<int, int> */
    private array $sendStoppedStreams = [];

    /** @var list<callable(int, int, int|null): void> */
    private array $streamResetCallbacks = [];

    /** @var list<callable(int, int): void> */
    private array $stopSendingCallbacks = [];

    /** @var list<callable(int, string, bool): void> */
    private array $streamCallbacks = [];

    private int $nextBidirectionalStreamIndex = 0;

    private int $nextUnidirectionalStreamIndex = 0;

    public function __construct(
        private readonly bool $isClient,
        private readonly int $maxBufferedStreamBytes = self::DEFAULT_MAX_BUFFERED_STREAM_BYTES,
        private readonly int $maxReceiveStreams = self::DEFAULT_MAX_RECEIVE_STREAMS,
    ) {
    }

    /**
     * @param callable(int, string, bool): void $callback
     */
    public function onStreamData(callable $callback): void
    {
        $this->streamCallbacks[] = $callback;
    }

    /**
     * @param callable(int, int, int|null): void $callback
     */
    public function onStreamReset(callable $callback): void
    {
        $this->streamResetCallbacks[] = $callback;

        foreach ($this->resetStreams as $streamId => $errorCode) {
            $callback($streamId, $errorCode, $this->resetReliableSizes[$streamId] ?? null);
        }
    }

    /**
     * @param callable(int, int): void $callback
     */
    public function onStopSending(callable $callback): void
    {
        $this->stopSendingCallbacks[] = $callback;

        foreach ($this->sendStoppedStreams as $streamId => $errorCode) {
            $callback($streamId, $errorCode);
        }
    }

    public function openBidirectional(int $base): int
    {
        if ($this->peerMaxStreamsBidi !== null && $this->nextBidirectionalStreamIndex >= $this->peerMaxStreamsBidi) {
            throw new QuicException('Peer bidirectional stream limit exceeded');
        }

        return $base + 4 * $this->nextBidirectionalStreamIndex++;
    }

    public function openUnidirectional(int $base): int
    {
        if ($this->peerMaxStreamsUni !== null && $this->nextUnidirectionalStreamIndex >= $this->peerMaxStreamsUni) {
            throw new QuicException('Peer unidirectional stream limit exceeded');
        }

        return $base + 4 * $this->nextUnidirectionalStreamIndex++;
    }

    public function assertWritable(int $streamId): void
    {
        if (isset($this->resetStreams[$streamId])) {
            throw new QuicException('Cannot write to a reset QUIC stream');
        }

        if (isset($this->sendStoppedStreams[$streamId])) {
            throw new QuicException('QUIC stream was stopped by peer');
        }

        if (($streamId & 0x03) === 0x02 && !$this->isClient) {
            throw new QuicException('Server cannot send data on a client-initiated unidirectional stream');
        }

        if (($streamId & 0x03) === 0x03 && $this->isClient) {
            throw new QuicException('Client cannot send data on a server-initiated unidirectional stream');
        }
    }

    public function sendOffset(int $streamId): int
    {
        return $this->sendStreamOffsets[$streamId] ?? 0;
    }

    public function setSendOffset(int $streamId, int $offset): void
    {
        $this->sendStreamOffsets[$streamId] = $offset;
    }

    /**
     * Validates stream and connection send flow-control limits for one chunk.
     */
    public function assertSendCapacity(int $streamId, int $offset, int $chunkLength): void
    {
        $streamLimit = $this->streamSendLimit($streamId);

        if ($offset + $chunkLength > $streamLimit) {
            throw new QuicException('Stream send flow control limit exceeded');
        }

        if ($this->peerMaxData !== null && $this->sendTotalStreamBytes + $chunkLength > $this->peerMaxData) {
            throw new QuicException('Connection send flow control limit exceeded');
        }
    }

    public function recordStreamBytesSent(int $bytes): void
    {
        $this->sendTotalStreamBytes += $bytes;
    }

    public function receivedStreamData(int $streamId): string
    {
        $state = $this->receiveStreams[$streamId] ?? null;

        return $state === null ? '' : $state['buffer']->buffer();
    }

    public function consumeStreamData(int $streamId): string
    {
        $state = $this->receiveStreams[$streamId] ?? null;

        if ($state === null) {
            return '';
        }

        $data = $state['buffer']->take($state['buffer']->bufferLength());

        if ($data === '') {
            return '';
        }

        $released = \strlen($data);
        $this->bufferedStreamBytes = \max(0, $this->bufferedStreamBytes - $released);
        $this->releaseReceiveCredit($streamId, $released);

        return $data;
    }

    public function closeReceiveStream(int $streamId): void
    {
        if (isset($this->closedReceiveStreams[$streamId])) {
            return;
        }

        $this->closedReceiveStreams[$streamId] = true;
        $state = $this->receiveStreams[$streamId] ?? null;

        if ($state === null) {
            return;
        }

        $freed = $state['buffer']->size();

        if ($freed > 0) {
            $state['buffer']->clear();
            $this->bufferedStreamBytes = \max(0, $this->bufferedStreamBytes - $freed);
            $this->releaseReceiveCredit($streamId, $freed);
        }

        $state['fin'] = true;
        $this->receiveStreams[$streamId] = $state;
    }

    public function bufferedStreamBytes(): int
    {
        return $this->bufferedStreamBytes;
    }

    public function isStreamFinished(int $streamId): bool
    {
        return ($this->receiveStreams[$streamId]['fin'] ?? false) || isset($this->closedReceiveStreams[$streamId]);
    }

    public function isStreamReset(int $streamId): bool
    {
        return isset($this->resetStreams[$streamId]);
    }

    public function resetErrorCode(int $streamId): ?int
    {
        return $this->resetStreams[$streamId] ?? null;
    }

    public function resetReliableSize(int $streamId): ?int
    {
        return $this->resetReliableSizes[$streamId] ?? null;
    }

    public function stopSendingErrorCode(int $streamId): ?int
    {
        return $this->sendStoppedStreams[$streamId] ?? null;
    }

    public function markResetStream(int $streamId, int $errorCode): int
    {
        $finalSize = $this->sendStreamOffsets[$streamId] ?? 0;
        $this->resetStreams[$streamId] = $errorCode;
        $this->resetReliableSizes[$streamId] = null;

        return $finalSize;
    }

    /**
     * @return array{finalSize: int, reliableSize: int}
     */
    public function markResetStreamAt(int $streamId, int $errorCode, int $reliableSize): array
    {
        $finalSize = $this->sendStreamOffsets[$streamId] ?? 0;
        $reliableSize = \max(0, \min($reliableSize, $finalSize));
        $this->resetStreams[$streamId] = $errorCode;
        $this->resetReliableSizes[$streamId] = $reliableSize;

        return ['finalSize' => $finalSize, 'reliableSize' => $reliableSize];
    }

    public function handleMaxData(int $maxData): void
    {
        $this->peerMaxData = \max($this->peerMaxData ?? 0, $maxData);
    }

    public function handleMaxStreamData(int $streamId, int $maxStreamData): void
    {
        $this->assertPeerReceiverRole($streamId);
        $current = $this->peerStreamMaxData[$streamId] ?? 0;
        $this->peerStreamMaxData[$streamId] = \max($current, $maxStreamData);
    }

    public function handleMaxStreams(bool $bidirectional, int $maxStreams): void
    {
        if ($bidirectional) {
            $this->peerMaxStreamsBidi = \max($this->peerMaxStreamsBidi ?? 0, $maxStreams);
        } else {
            $this->peerMaxStreamsUni = \max($this->peerMaxStreamsUni ?? 0, $maxStreams);
        }
    }

    public function handleResetStream(int $streamId, int $errorCode, ?int $finalSize = null): void
    {
        $this->assertPeerStreamWithinLimit($streamId);
        $this->assertPeerSenderRole($streamId);
        $state = $this->receiveStreams[$streamId] ?? [
            'buffer' => new ReassemblyBufferState(self::DEFAULT_MAX_PENDING_CHUNKS, $this->maxBufferedStreamBytes),
            'fin' => false,
            'finReceived' => false,
            'finalSize' => null,
        ];
        $this->applyFinalSize($streamId, $state, $finalSize);
        $this->resetStreams[$streamId] = $errorCode;
        $this->resetReliableSizes[$streamId] = null;
        $state['fin'] = true;
        $state['finReceived'] = true;
        $this->receiveStreams[$streamId] = $state;

        foreach ($this->streamResetCallbacks as $callback) {
            $callback($streamId, $errorCode, null);
        }
    }

    public function handleResetStreamAt(int $streamId, int $errorCode, int $reliableSize, ?int $finalSize = null): void
    {
        $this->assertPeerStreamWithinLimit($streamId);

        if ($finalSize !== null && ($reliableSize < 0 || $reliableSize > $finalSize)) {
            throw new QuicException('RESET_STREAM_AT reliable size exceeds final size', self::ERROR_FINAL_SIZE);
        }

        $this->assertPeerSenderRole($streamId);
        $state = $this->receiveStreams[$streamId] ?? [
            'buffer' => new ReassemblyBufferState(self::DEFAULT_MAX_PENDING_CHUNKS, $this->maxBufferedStreamBytes),
            'fin' => false,
            'finReceived' => false,
            'finalSize' => null,
        ];
        $this->applyFinalSize($streamId, $state, $finalSize);
        $this->resetStreams[$streamId] = $errorCode;
        $this->resetReliableSizes[$streamId] = $reliableSize;
        $state['fin'] = true;
        $state['finReceived'] = true;
        $this->receiveStreams[$streamId] = $state;

        foreach ($this->streamResetCallbacks as $callback) {
            $callback($streamId, $errorCode, $reliableSize);
        }
    }

    public function handleStopSending(int $streamId, int $errorCode): void
    {
        $this->assertPeerReceiverRole($streamId);
        $this->sendStoppedStreams[$streamId] = $errorCode;

        foreach ($this->stopSendingCallbacks as $callback) {
            $callback($streamId, $errorCode);
        }
    }

    public function applyControlFrame(Frame $frame): bool
    {
        if ($frame instanceof MaxDataFrame) {
            $this->handleMaxData($frame->maxData);

            return true;
        }

        if ($frame instanceof MaxStreamDataFrame) {
            $this->handleMaxStreamData($frame->streamId, $frame->maxStreamData);

            return true;
        }

        if ($frame instanceof MaxStreamsFrame) {
            $this->handleMaxStreams($frame->bidirectional, $frame->maxStreams);

            return true;
        }

        if ($frame instanceof ResetStreamFrame) {
            $this->handleResetStream($frame->streamId, $frame->errorCode, $frame->finalSize);

            return true;
        }

        if ($frame instanceof ResetStreamAtFrame) {
            $this->handleResetStreamAt(
                $frame->streamId,
                $frame->errorCode,
                $frame->reliableSize,
                $frame->finalSize,
            );

            return true;
        }

        if ($frame instanceof StopSendingFrame) {
            $this->handleStopSending($frame->streamId, $frame->errorCode);

            return true;
        }

        return false;
    }

    public function handleStreamFrame(StreamFrame $frame): void
    {
        $this->assertPeerStreamWithinLimit($frame->streamId);
        $this->assertPeerSenderRole($frame->streamId);

        if (isset($this->resetStreams[$frame->streamId]) || isset($this->closedReceiveStreams[$frame->streamId])) {
            return;
        }

        $streamMax = $this->localStreamReceiveMax[$frame->streamId]
            ??= $this->initialReceiveStreamLimit($frame->streamId);
        $dataLength = \strlen($frame->data);

        if ($frame->offset < 0 || $frame->offset > \PHP_INT_MAX - $dataLength) {
            throw new QuicException('Stream receive flow control limit exceeded', self::ERROR_FLOW_CONTROL);
        }

        $frameEnd = $frame->offset + $dataLength;

        if ($frameEnd > $streamMax) {
            throw new QuicException('Stream receive flow control limit exceeded', self::ERROR_FLOW_CONTROL);
        }

        $existing = $this->receiveStreams[$frame->streamId] ?? null;

        if ($existing !== null) {
            if ($existing['finalSize'] !== null) {
                if ($frameEnd > $existing['finalSize'] || ($frame->fin && $frameEnd !== $existing['finalSize'])) {
                    throw new QuicException('STREAM data conflicts with final size', self::ERROR_FINAL_SIZE);
                }
            }

            if ($frame->fin) {
                if ($existing['finalSize'] !== null && $existing['finalSize'] !== $frameEnd) {
                    throw new QuicException('STREAM final size changed', self::ERROR_FINAL_SIZE);
                }

                if ($existing['buffer']->highestEnd() > $frameEnd) {
                    throw new QuicException('STREAM final size is smaller than received data', self::ERROR_FINAL_SIZE);
                }
            }
        }

        if ($existing === null) {
            if (\count($this->receiveStreams) >= $this->maxReceiveStreams) {
                throw new QuicException('Too many receive streams', self::ERROR_FLOW_CONTROL);
            }

            $this->receiveStreams[$frame->streamId] = [
                'buffer' => new ReassemblyBufferState(self::DEFAULT_MAX_PENDING_CHUNKS, $this->maxBufferedStreamBytes),
                'fin' => false,
                'finReceived' => false,
                'finalSize' => null,
            ];
        }

        $state = &$this->receiveStreams[$frame->streamId];
        $result = $state['buffer']->append(
            $frame->offset,
            $frame->data,
            $streamMax,
            $this->localMaxData,
            $this->localTotalReceived,
            self::ERROR_FLOW_CONTROL,
            $this->maxBufferedStreamBytes,
            $this->bufferedStreamBytes,
        );
        $newData = $result['appended'];
        $accepted = $result['accepted'];

        if ($accepted > 0) {
            $this->localTotalReceived += $accepted;
            $this->bufferedStreamBytes += $accepted;
        }

        $alreadyDelivered = $state['fin'];

        if ($frame->fin) {
            $state['finReceived'] = true;
            $state['finalSize'] = $frameEnd;
        }

        $finNow = !$alreadyDelivered
            && $state['finReceived']
            && $state['finalSize'] !== null
            && $state['buffer']->contiguousEnd() >= $state['finalSize'];

        if ($finNow) {
            $state['fin'] = true;
        }

        $finToDeliver = $finNow;

        if ($newData === '' && !$finToDeliver) {
            return;
        }

        foreach ($this->streamCallbacks as $callback) {
            $callback($frame->streamId, $newData, $finToDeliver);
        }
    }

    /**
     * @param array{buffer: ReassemblyBufferState, fin: bool, finReceived: bool, finalSize: ?int} $state
     */
    private function applyFinalSize(int $streamId, array &$state, ?int $finalSize): void
    {
        if ($finalSize === null) {
            return;
        }

        $streamMax = $this->localStreamReceiveMax[$streamId]
            ??= $this->initialReceiveStreamLimit($streamId);

        if ($finalSize < 0 || $finalSize > $streamMax) {
            throw new QuicException('RESET_STREAM final size exceeds flow control limit', self::ERROR_FLOW_CONTROL);
        }

        if ($state['finalSize'] !== null && $state['finalSize'] !== $finalSize) {
            throw new QuicException('Stream final size changed', self::ERROR_FINAL_SIZE);
        }

        if ($state['buffer']->highestEnd() > $finalSize) {
            throw new QuicException('Stream final size is smaller than received data', self::ERROR_FINAL_SIZE);
        }

        $state['finalSize'] = $finalSize;
    }

    private function releaseReceiveCredit(int $streamId, int $released): void
    {
        if ($released <= 0) {
            return;
        }

        $this->localMaxData += $released;
        $this->pendingMaxData = $this->localMaxData;
        $streamMax = $this->localStreamReceiveMax[$streamId]
            ?? $this->initialReceiveStreamLimit($streamId);
        $this->localStreamReceiveMax[$streamId] = $streamMax + $released;
        $this->pendingMaxStreamData[$streamId] = $this->localStreamReceiveMax[$streamId];
    }

    public function initializeSendLimits(TransportParameters $parameters): void
    {
        if ($this->sendLimitsInitialized) {
            return;
        }

        $this->peerParameters = $parameters;
        $this->peerMaxData = $parameters->initialMaxData;
        $this->peerMaxStreamsBidi = $parameters->initialMaxStreamsBidi;
        $this->peerMaxStreamsUni = $parameters->initialMaxStreamsUni;
        $this->sendLimitsInitialized = true;
    }

    public function initializeReceiveLimits(TransportParameters $parameters): void
    {
        if ($this->receiveLimitsInitialized) {
            return;
        }

        $this->localParameters = $parameters;
        $this->localMaxData = $parameters->initialMaxData;
        $this->receiveLimitsInitialized = true;
    }

    public function pendingMaxData(): ?int
    {
        return $this->pendingMaxData;
    }

    /**
     * @return array<int, int>
     */
    public function pendingMaxStreamData(): array
    {
        return $this->pendingMaxStreamData;
    }

    public function clearPendingFlowControl(): void
    {
        $this->pendingMaxData = null;
        $this->pendingMaxStreamData = [];
    }

    private function streamSendLimit(int $streamId): int
    {
        if (isset($this->peerStreamMaxData[$streamId])) {
            return $this->peerStreamMaxData[$streamId];
        }

        $parameters = $this->peerParameters;

        if ($parameters === null) {
            throw new QuicException('Peer transport parameters are not available');
        }

        $isUnidirectional = ($streamId & 0x02) !== 0;
        $localInitiated = ($streamId & 0x01) === ($this->isClient ? 0 : 1);

        if ($isUnidirectional) {
            $limit = $parameters->initialMaxStreamDataUni;
        } elseif ($localInitiated) {
            $limit = $parameters->initialMaxStreamDataBidiRemote;
        } else {
            $limit = $parameters->initialMaxStreamDataBidiLocal;
        }

        $this->peerStreamMaxData[$streamId] = $limit;

        return $limit;
    }

    private function assertPeerStreamWithinLimit(int $streamId): void
    {
        $parameters = $this->localParameters;

        if ($parameters === null) {
            throw new QuicException('Local transport parameters are not available');
        }

        $localInitiated = ($streamId & 0x01) === ($this->isClient ? 0 : 1);

        if ($localInitiated) {
            return;
        }

        $streamIndex = \intdiv($streamId, 4);

        if (($streamId & 0x02) !== 0) {
            if ($streamIndex >= $parameters->initialMaxStreamsUni) {
                throw new QuicException('Peer unidirectional stream limit exceeded');
            }

            return;
        }

        if ($streamIndex >= $parameters->initialMaxStreamsBidi) {
            throw new QuicException('Peer bidirectional stream limit exceeded');
        }
    }

    private function assertPeerSenderRole(int $streamId): void
    {
        $isUnidirectional = ($streamId & 0x02) !== 0;
        $localInitiated = ($streamId & 0x01) === ($this->isClient ? 0 : 1);

        if ($isUnidirectional && $localInitiated) {
            throw new QuicException('Peer must not send stream data on a locally initiated unidirectional stream', self::ERROR_STREAM_STATE);
        }
    }

    private function assertPeerReceiverRole(int $streamId): void
    {
        $isUnidirectional = ($streamId & 0x02) !== 0;
        $localInitiated = ($streamId & 0x01) === ($this->isClient ? 0 : 1);

        if ($isUnidirectional && !$localInitiated) {
            throw new QuicException('Peer must not send receiver control frames on its own unidirectional stream', self::ERROR_STREAM_STATE);
        }
    }

    private function initialReceiveStreamLimit(int $streamId): int
    {
        $parameters = $this->localParameters;

        if ($parameters === null) {
            throw new QuicException('Local transport parameters are not available');
        }

        $isUnidirectional = ($streamId & 0x02) !== 0;
        $localInitiated = ($streamId & 0x01) === ($this->isClient ? 0 : 1);

        if ($isUnidirectional) {
            return $parameters->initialMaxStreamDataUni;
        }

        return $localInitiated
            ? $parameters->initialMaxStreamDataBidiLocal
            : $parameters->initialMaxStreamDataBidiRemote;
    }
}
