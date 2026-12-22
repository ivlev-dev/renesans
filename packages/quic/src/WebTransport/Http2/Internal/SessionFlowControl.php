<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2\Internal;

use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;

/**
 * Session-level flow-control limits, accounting and blocked-feedback state.
 *
 * @internal
 */
final class SessionFlowControl
{
    public const int DEFAULT_INITIAL_LIMIT = 1_048_576;

    private int $sendMaxData;

    private int $sendMaxStreamsBidi;

    private int $sendMaxStreamsUni;

    private int $sendMaxStreamDataUni;

    private int $sendMaxStreamDataLocalBidi;

    private int $sendMaxStreamDataRemoteBidi;

    private int $recvMaxData;

    private int $recvMaxStreamsBidi;

    private int $recvMaxStreamsUni;

    private int $recvMaxStreamDataUni;

    private int $recvMaxStreamDataLocalBidi;

    private int $recvMaxStreamDataRemoteBidi;

    private int $sendDataSent = 0;

    private int $recvDataReceived = 0;

    private int $bidiStreamsOpened = 0;

    private int $uniStreamsOpened = 0;

    private int $remoteBidiHighWater = 0;

    private int $remoteUniHighWater = 0;

    private ?int $blockedDataLimit = null;

    private ?int $blockedStreamsBidiLimit = null;

    private ?int $blockedStreamsUniLimit = null;

    private ?int $sentDataBlocked = null;

    private ?int $sentStreamsBlockedBidi = null;

    private ?int $sentStreamsBlockedUni = null;

    /** @var array<int, int> */
    private array $sentStreamDataBlocked = [];

    public function __construct(
        int $initialMaxData = self::DEFAULT_INITIAL_LIMIT,
        int $initialMaxStreamsBidi = 100,
        int $initialMaxStreamsUni = 100,
        ?int $initialRecvMaxData = null,
        ?int $initialRecvMaxStreamsBidi = null,
        ?int $initialRecvMaxStreamsUni = null,
        ?int $initialSendStreamDataUni = null,
        ?int $initialSendStreamDataLocalBidi = null,
        ?int $initialSendStreamDataRemoteBidi = null,
        ?int $initialRecvStreamDataUni = null,
        ?int $initialRecvStreamDataLocalBidi = null,
        ?int $initialRecvStreamDataRemoteBidi = null,
    ) {
        $this->sendMaxData = $initialMaxData;
        $this->sendMaxStreamsBidi = $initialMaxStreamsBidi;
        $this->sendMaxStreamsUni = $initialMaxStreamsUni;
        $this->recvMaxData = $initialRecvMaxData ?? $initialMaxData;
        $this->recvMaxStreamsBidi = $initialRecvMaxStreamsBidi ?? $initialMaxStreamsBidi;
        $this->recvMaxStreamsUni = $initialRecvMaxStreamsUni ?? $initialMaxStreamsUni;
        $this->sendMaxStreamDataUni = $initialSendStreamDataUni ?? self::DEFAULT_INITIAL_LIMIT;
        $this->sendMaxStreamDataLocalBidi = $initialSendStreamDataLocalBidi ?? self::DEFAULT_INITIAL_LIMIT;
        $this->sendMaxStreamDataRemoteBidi = $initialSendStreamDataRemoteBidi ?? self::DEFAULT_INITIAL_LIMIT;
        $this->recvMaxStreamDataUni = $initialRecvStreamDataUni ?? self::DEFAULT_INITIAL_LIMIT;
        $this->recvMaxStreamDataLocalBidi = $initialRecvStreamDataLocalBidi ?? self::DEFAULT_INITIAL_LIMIT;
        $this->recvMaxStreamDataRemoteBidi = $initialRecvStreamDataRemoteBidi ?? self::DEFAULT_INITIAL_LIMIT;

        foreach ([
            $this->sendMaxData,
            $this->sendMaxStreamsBidi,
            $this->sendMaxStreamsUni,
            $this->sendMaxStreamDataUni,
            $this->sendMaxStreamDataLocalBidi,
            $this->sendMaxStreamDataRemoteBidi,
            $this->recvMaxData,
            $this->recvMaxStreamsBidi,
            $this->recvMaxStreamsUni,
            $this->recvMaxStreamDataUni,
            $this->recvMaxStreamDataLocalBidi,
            $this->recvMaxStreamDataRemoteBidi,
        ] as $limit) {
            if ($limit < 0) {
                throw new Http3Exception('WebTransport flow control limits must not be negative');
            }
        }

        foreach ([$this->sendMaxStreamsBidi, $this->sendMaxStreamsUni, $this->recvMaxStreamsBidi, $this->recvMaxStreamsUni] as $limit) {
            if ($limit > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
                throw new Http3Exception('WebTransport stream limit exceeds 2^60');
            }
        }
    }

    public function sendMaxData(): int
    {
        return $this->sendMaxData;
    }

    public function receiveMaxData(): int
    {
        return $this->recvMaxData;
    }

    public function sendMaxStreams(bool $bidirectional): int
    {
        return $bidirectional ? $this->sendMaxStreamsBidi : $this->sendMaxStreamsUni;
    }

    public function receiveMaxStreams(bool $bidirectional): int
    {
        return $bidirectional ? $this->recvMaxStreamsBidi : $this->recvMaxStreamsUni;
    }

    public function sendMaxStreamData(bool $unidirectional, bool $localBidi): int
    {
        if ($unidirectional) {
            return $this->sendMaxStreamDataUni;
        }

        return $localBidi ? $this->sendMaxStreamDataLocalBidi : $this->sendMaxStreamDataRemoteBidi;
    }

    public function sendMaxStreamDataUni(): int
    {
        return $this->sendMaxStreamDataUni;
    }

    public function sendMaxStreamDataLocalBidi(): int
    {
        return $this->sendMaxStreamDataLocalBidi;
    }

    public function sendMaxStreamDataRemoteBidi(): int
    {
        return $this->sendMaxStreamDataRemoteBidi;
    }

    public function receiveMaxStreamDataUni(): int
    {
        return $this->recvMaxStreamDataUni;
    }

    public function receiveMaxStreamDataLocalBidi(): int
    {
        return $this->recvMaxStreamDataLocalBidi;
    }

    public function receiveMaxStreamDataRemoteBidi(): int
    {
        return $this->recvMaxStreamDataRemoteBidi;
    }

    public function blockedDataLimit(): ?int
    {
        return $this->blockedDataLimit;
    }

    public function blockedStreamsBidiLimit(): ?int
    {
        return $this->blockedStreamsBidiLimit;
    }

    public function blockedStreamsUniLimit(): ?int
    {
        return $this->blockedStreamsUniLimit;
    }

    public function blockedStreamsLimit(bool $bidirectional): ?int
    {
        return $bidirectional ? $this->blockedStreamsBidiLimit : $this->blockedStreamsUniLimit;
    }

    public function applyReceiveLimits(
        int $maxData,
        int $maxStreamsBidi,
        int $maxStreamsUni,
        int $streamDataUni,
        int $streamDataLocalBidi,
        int $streamDataRemoteBidi,
    ): void {
        $checks = [$maxData, $maxStreamsBidi, $maxStreamsUni, $streamDataUni, $streamDataLocalBidi, $streamDataRemoteBidi];

        foreach ($checks as $value) {
            if ($value < 0) {
                throw new Http3Exception('WebTransport flow control limits must not be negative');
            }
        }

        if ($maxStreamsBidi > WebTransportHttp2Settings::MAX_STREAM_COUNT || $maxStreamsUni > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
            throw new Http3Exception('WebTransport stream limit exceeds 2^60');
        }

        $this->recvMaxData = $maxData;
        $this->recvMaxStreamsBidi = $maxStreamsBidi;
        $this->recvMaxStreamsUni = $maxStreamsUni;
        $this->recvMaxStreamDataUni = $streamDataUni;
        $this->recvMaxStreamDataLocalBidi = $streamDataLocalBidi;
        $this->recvMaxStreamDataRemoteBidi = $streamDataRemoteBidi;
    }

    /**
     * @param array<string, int> $limits
     */
    public function applyPeerHeaderLimits(array $limits): void
    {
        if (isset($limits['u'])) {
            $this->sendMaxStreamDataUni = \max($this->sendMaxStreamDataUni, $limits['u']);
        }

        if (isset($limits['bl'])) {
            $this->sendMaxStreamDataRemoteBidi = \max($this->sendMaxStreamDataRemoteBidi, $limits['bl']);
        }

        if (isset($limits['br'])) {
            $this->sendMaxStreamDataLocalBidi = \max($this->sendMaxStreamDataLocalBidi, $limits['br']);
        }
    }

    public function grantMaxData(int $maxData): void
    {
        if ($maxData < 0 || $maxData > WebTransportHttp2Settings::MAX_VARINT) {
            throw new Http3Exception('WebTransport maximum data must be a non-negative varint');
        }

        if ($maxData <= $this->recvMaxData) {
            throw new Http3Exception('WebTransport maximum data must strictly increase');
        }

        $this->recvMaxData = $maxData;
    }

    public function grantMaxStreams(bool $bidirectional, int $maxStreams): void
    {
        if ($maxStreams < 0 || $maxStreams > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
            throw new Http3Exception('WebTransport maximum streams must be in range 0..2^60');
        }

        $current = $bidirectional ? $this->recvMaxStreamsBidi : $this->recvMaxStreamsUni;

        if ($maxStreams <= $current) {
            throw new Http3Exception('WebTransport maximum streams must strictly increase');
        }

        if ($bidirectional) {
            $this->recvMaxStreamsBidi = $maxStreams;
        } else {
            $this->recvMaxStreamsUni = $maxStreams;
        }
    }

    public function updateSendMaxData(int $maxData): void
    {
        $this->sendMaxData = $maxData;
        $this->sentDataBlocked = null;
    }

    public function updateSendMaxStreams(bool $bidirectional, int $maxStreams): void
    {
        if ($bidirectional) {
            $this->sendMaxStreamsBidi = $maxStreams;
            $this->sentStreamsBlockedBidi = null;
        } else {
            $this->sendMaxStreamsUni = $maxStreams;
            $this->sentStreamsBlockedUni = null;
        }
    }

    public function recordBlockedDataLimit(int $limit): void
    {
        $this->blockedDataLimit = $limit;
    }

    public function recordBlockedStreamsLimit(bool $bidirectional, int $limit): void
    {
        if ($bidirectional) {
            $this->blockedStreamsBidiLimit = $limit;
        } else {
            $this->blockedStreamsUniLimit = $limit;
        }
    }

    public function reserveDataBlocked(?int $limit): ?int
    {
        $limit ??= $this->sendMaxData;

        if ($this->sentDataBlocked === $limit) {
            return null;
        }

        $this->sentDataBlocked = $limit;

        return $limit;
    }

    public function reserveStreamsBlocked(bool $bidirectional, ?int $limit): ?int
    {
        $limit ??= $bidirectional ? $this->sendMaxStreamsBidi : $this->sendMaxStreamsUni;

        if ($limit < 0 || $limit > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
            throw new Http3Exception('WebTransport maximum streams must be in range 0..2^60');
        }

        if ($bidirectional) {
            if ($this->sentStreamsBlockedBidi === $limit) {
                return null;
            }

            $this->sentStreamsBlockedBidi = $limit;
        } else {
            if ($this->sentStreamsBlockedUni === $limit) {
                return null;
            }

            $this->sentStreamsBlockedUni = $limit;
        }

        return $limit;
    }

    public function reserveStreamDataBlocked(int $streamId, int $limit): bool
    {
        if (($this->sentStreamDataBlocked[$streamId] ?? null) === $limit) {
            return false;
        }

        $this->sentStreamDataBlocked[$streamId] = $limit;

        return true;
    }

    public function clearStreamDataBlocked(int $streamId): void
    {
        unset($this->sentStreamDataBlocked[$streamId]);
    }

    public function clearAllStreamDataBlocked(): void
    {
        $this->sentStreamDataBlocked = [];
    }

    public function wouldExceedSendData(int $length): bool
    {
        return $this->sendDataSent + $length > $this->sendMaxData;
    }

    public function wouldExceedReceiveData(int $length): bool
    {
        return $this->recvDataReceived + $length > $this->recvMaxData;
    }

    public function recordSentData(int $length): void
    {
        $this->sendDataSent += $length;
    }

    public function recordReceivedData(int $length): void
    {
        $this->recvDataReceived += $length;
    }

    public function canOpenStream(bool $bidirectional): bool
    {
        return $bidirectional
            ? $this->bidiStreamsOpened < $this->sendMaxStreamsBidi
            : $this->uniStreamsOpened < $this->sendMaxStreamsUni;
    }

    public function allocateLocalStreamId(bool $bidirectional, bool $isServer): int
    {
        if ($bidirectional) {
            $streamId = ($isServer ? 1 : 0) + 4 * $this->bidiStreamsOpened;
        } else {
            $streamId = ($isServer ? 3 : 2) + 4 * $this->uniStreamsOpened;
        }

        if ($streamId > WebTransportHttp2Settings::MAX_VARINT) {
            throw new Http3Exception('WebTransport stream identifiers exhausted');
        }

        if ($bidirectional) {
            $this->bidiStreamsOpened++;
        } else {
            $this->uniStreamsOpened++;
        }

        return $streamId;
    }

    public function remoteHighWater(bool $unidirectional): int
    {
        return $unidirectional ? $this->remoteUniHighWater : $this->remoteBidiHighWater;
    }

    public function advanceRemoteHighWater(bool $unidirectional, int $streamIndex): void
    {
        if ($unidirectional) {
            $this->remoteUniHighWater = $streamIndex;
        } else {
            $this->remoteBidiHighWater = $streamIndex;
        }
    }
}
