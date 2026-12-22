<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use LogicException;
use Renesans\Http2\ErrorCode;

/**
 * Shared HTTP/2 connection and stream flow-control windows, WINDOW_UPDATE
 * credit accounting and withheld-credit ledger.
 */
final class FlowControl
{
    public const int MAX_WINDOW = 0x7FFFFFFF;

    private int $peerInitialWindowSize;

    private int $connectionSendWindow;

    private int $connectionReceiveWindow;

    private int $connectionPendingReceiveCredit = 0;

    /** @var array<int, int> */
    private array $withheldStreamCredits = [];

    public function __construct(
        private readonly FlowControlConfig $config,
    ) {
        $this->peerInitialWindowSize = $config->peerInitialWindowSize;
        $this->connectionSendWindow = $config->connectionSendWindow;
        $this->connectionReceiveWindow = $config->connectionReceiveWindow;
    }

    public function localInitialWindowSize(): int
    {
        return $this->config->localInitialWindowSize;
    }

    public function peerInitialWindowSize(): int
    {
        return $this->peerInitialWindowSize;
    }

    public function connectionSendWindow(): int
    {
        return $this->connectionSendWindow;
    }

    public function connectionReceiveWindow(): int
    {
        return $this->connectionReceiveWindow;
    }

    public function connectionPendingReceiveCredit(): int
    {
        return $this->connectionPendingReceiveCredit;
    }

    public function availableSend(Stream $stream, int $maxFrameSize): int
    {
        return \max(0, \min($stream->sendWindow, $this->connectionSendWindow, $maxFrameSize));
    }

    public function consumeSend(Stream $stream, int $bytes): void
    {
        if (
            $bytes < 0
            || $bytes > $stream->sendWindow
            || $bytes > $this->connectionSendWindow
        ) {
            throw new LogicException('HTTP/2 send flow-control window exceeded');
        }

        $stream->sendWindow -= $bytes;
        $this->connectionSendWindow -= $bytes;
    }

    public function tryAddConnectionSendWindow(int $increment): bool
    {
        if ($increment < 1 || $this->connectionSendWindow + $increment > self::MAX_WINDOW) {
            return false;
        }

        $this->connectionSendWindow += $increment;

        return true;
    }

    public function tryAddStreamSendWindow(Stream $stream, int $increment): bool
    {
        if ($increment < 1 || $stream->sendWindow + $increment > self::MAX_WINDOW) {
            return false;
        }

        $stream->sendWindow += $increment;

        return true;
    }

    /**
     * Applies a peer SETTINGS_INITIAL_WINDOW_SIZE change to all active streams.
     *
     * @param array<int, Stream> $streams
     */
    public function applyPeerInitialWindowSize(int $newInitialWindowSize, array $streams): void
    {
        if ($newInitialWindowSize < 0 || $newInitialWindowSize > self::MAX_WINDOW) {
            throw ConnectionError::connection(
                ErrorCode::FLOW_CONTROL_ERROR,
                'INITIAL_WINDOW_SIZE exceeds 2147483647',
            );
        }

        $delta = $newInitialWindowSize - $this->peerInitialWindowSize;

        if ($delta !== 0) {
            foreach ($streams as $stream) {
                if ($stream->sendWindow + $delta > self::MAX_WINDOW) {
                    throw ConnectionError::connection(ErrorCode::FLOW_CONTROL_ERROR, 'Stream send window overflow');
                }
            }

            foreach ($streams as $stream) {
                $stream->sendWindow += $delta;
            }
        }

        $this->peerInitialWindowSize = $newInitialWindowSize;
    }

    public function receiveConnection(int $flowLength): void
    {
        if ($flowLength < 0) {
            throw new LogicException('Negative HTTP/2 flow-control length');
        }

        if ($flowLength > $this->connectionReceiveWindow) {
            throw ConnectionError::connection(
                ErrorCode::FLOW_CONTROL_ERROR,
                'Connection receive window exceeded',
            );
        }

        $this->connectionReceiveWindow -= $flowLength;
    }

    public function receiveStream(Stream $stream, int $flowLength): bool
    {
        if ($flowLength < 0) {
            throw new LogicException('Negative HTTP/2 flow-control length');
        }

        if ($flowLength > $stream->receiveWindow) {
            return false;
        }

        $stream->receiveWindow -= $flowLength;

        return true;
    }

    public function creditConnection(int $bytes, bool $force = false, bool $backpressured = false): ?int
    {
        if ($bytes <= 0) {
            return null;
        }

        $this->connectionPendingReceiveCredit += $bytes;

        return $this->flushConnectionReceiveCredit($force, $backpressured);
    }

    public function flushConnectionReceiveCredit(bool $force = false, bool $backpressured = false): ?int
    {
        $pending = $this->connectionPendingReceiveCredit;

        if ($pending <= 0) {
            return null;
        }

        if (
            !$force
            && (
                $backpressured
                || (
                    $pending < $this->config->connectionCreditThreshold
                    && $this->connectionReceiveWindow > $this->config->connectionCreditLowWatermark
                )
            )
        ) {
            return null;
        }

        if ($this->connectionReceiveWindow + $pending > self::MAX_WINDOW) {
            throw ConnectionError::connection(
                ErrorCode::FLOW_CONTROL_ERROR,
                'Connection receive window overflow',
            );
        }

        $this->connectionPendingReceiveCredit = 0;
        $this->connectionReceiveWindow += $pending;

        return $pending;
    }

    public function creditStream(Stream $stream, int $bytes, bool $force = false, bool $backpressured = false): ?int
    {
        if ($bytes <= 0 || $stream->reset || $stream->endStreamReceived) {
            return null;
        }

        $stream->pendingReceiveCredit += $bytes;

        return $this->flushStreamReceiveCredit($stream, $force, $backpressured);
    }

    public function flushStreamReceiveCredit(Stream $stream, bool $force = false, bool $backpressured = false): ?int
    {
        $pending = $stream->pendingReceiveCredit;

        if ($pending <= 0) {
            return null;
        }

        if ($stream->reset || $stream->endStreamReceived) {
            $stream->pendingReceiveCredit = 0;

            return null;
        }

        if (
            !$force
            && (
                $backpressured
                || (
                    $pending < $this->config->streamCreditThreshold
                    && $stream->receiveWindow > $this->config->streamCreditLowWatermark
                )
            )
        ) {
            return null;
        }

        if ($stream->receiveWindow + $pending > self::MAX_WINDOW) {
            $stream->pendingReceiveCredit = 0;

            throw ConnectionError::stream(
                $stream->id,
                ErrorCode::FLOW_CONTROL_ERROR,
                'Stream receive window overflow',
            );
        }

        $stream->pendingReceiveCredit = 0;
        $stream->receiveWindow += $pending;

        return $pending;
    }

    public function discardStreamCredit(Stream $stream): void
    {
        $stream->pendingReceiveCredit = 0;
    }

    public function withholdStreamCredit(int $streamId, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        $this->withheldStreamCredits[$streamId] = ($this->withheldStreamCredits[$streamId] ?? 0) + $bytes;
    }

    public function releaseStreamCredit(int $streamId, int $bytes): int
    {
        if ($bytes <= 0) {
            return 0;
        }

        $unacked = $this->withheldStreamCredits[$streamId] ?? 0;

        if ($unacked <= 0) {
            return 0;
        }

        $release = \min($bytes, $unacked);

        if ($release === $unacked) {
            unset($this->withheldStreamCredits[$streamId]);
        } else {
            $this->withheldStreamCredits[$streamId] = $unacked - $release;
        }

        return $release;
    }

    public function clearStreamCredit(int $streamId): int
    {
        $unacked = $this->withheldStreamCredits[$streamId] ?? 0;
        unset($this->withheldStreamCredits[$streamId]);

        return $unacked;
    }

    /**
     * @return array<int, int>
     */
    public function withheldStreamCredits(): array
    {
        return $this->withheldStreamCredits;
    }

    public function withheldStreamCreditFor(int $streamId): int
    {
        return $this->withheldStreamCredits[$streamId] ?? 0;
    }

    public function clearWithheldStreamCredits(): void
    {
        $this->withheldStreamCredits = [];
    }
}
