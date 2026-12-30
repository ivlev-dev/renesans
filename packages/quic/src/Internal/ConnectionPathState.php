<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\ConnectionId;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\NewConnectionIdFrame;
use Renesans\Quic\Frame\PathResponseFrame;
use Renesans\Quic\Frame\RetireConnectionIdFrame;
use Renesans\Quic\QuicException;

/**
 * Connection ID pools and path validation state for a QUIC connection.
 *
 * @internal
 */
final class ConnectionPathState
{
    private int $nextLocalSequence = 0;

    /** @var array<int, ConnectionId> */
    private array $localConnectionIds = [];

    /** @var array<int, array{cid: ConnectionId, token: string}> */
    private array $peerConnectionIds = [];

    private int $activePeerSequence = 0;

    private ?ConnectionId $activePeerConnectionId = null;

    private ?string $activePeerToken = null;

    private ?string $pendingPathChallenge = null;

    private ?bool $previousPathValidated = null;

    private bool $pathValidated = false;

    private int $activeConnectionIdLimit = 8;

    /** @var list<int> */
    private array $retiredPeerSequences = [];

    /** @var array{sequence: int, connectionId: ConnectionId, token: string}|null */
    private ?array $activePeerChange = null;

    public function setActiveConnectionIdLimit(int $limit): void
    {
        if ($limit < 2) {
            throw new \InvalidArgumentException('active_connection_id_limit must be at least 2');
        }

        $this->activeConnectionIdLimit = $limit;
    }

    public function registerLocalConnectionId(int $sequence, ConnectionId $connectionId): void
    {
        $this->localConnectionIds[$sequence] = $connectionId;
    }

    public function registerActivePeerConnection(ConnectionId $connectionId, ?string $token = null): void
    {
        $this->activePeerConnectionId = $connectionId;
        $this->activePeerToken = $token;
    }

    /**
     * @return array{sequence: int, connectionId: ConnectionId}
     */
    public function issueLocalConnectionId(): array
    {
        $sequence = ++$this->nextLocalSequence;
        $connectionId = new ConnectionId(\random_bytes(8));
        $this->localConnectionIds[$sequence] = $connectionId;

        return ['sequence' => $sequence, 'connectionId' => $connectionId];
    }

    public function retireLocalConnectionId(int $sequence): void
    {
        if ($sequence < 0 || $sequence > $this->nextLocalSequence) {
            throw new QuicException('RETIRE_CONNECTION_ID references an unknown sequence number', 0x0A);
        }

        unset($this->localConnectionIds[$sequence]);
    }

    public function matchesLocalConnectionId(string $bytes): bool
    {
        foreach ($this->localConnectionIds as $connectionId) {
            if ($connectionId->bytes === $bytes) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function localConnectionIdBytes(): array
    {
        $bytes = [];

        foreach ($this->localConnectionIds as $connectionId) {
            $bytes[] = $connectionId->bytes;
        }

        return $bytes;
    }

    public function handleNewConnectionId(
        int $sequenceNumber,
        ConnectionId $connectionId,
        string $statelessResetToken,
        int $retirePriorTo,
    ): void {
        if ($sequenceNumber < 0 || $retirePriorTo > $sequenceNumber) {
            throw new QuicException('NEW_CONNECTION_ID sequence numbers are invalid', 0x0A);
        }

        if (\strlen($statelessResetToken) !== 16) {
            throw new QuicException('NEW_CONNECTION_ID stateless reset token must be 16 bytes', 0x0A);
        }

        if ($sequenceNumber === $this->activePeerSequence) {
            if ($this->activePeerConnectionId !== null && !$this->activePeerConnectionId->equals($connectionId)) {
                throw new QuicException('NEW_CONNECTION_ID reuses active sequence with a different connection ID', 0x0A);
            }

            if ($this->activePeerToken !== null && !\hash_equals($this->activePeerToken, $statelessResetToken)) {
                throw new QuicException('NEW_CONNECTION_ID reuses active sequence with a different reset token', 0x0A);
            }

            return;
        }

        $existing = $this->peerConnectionIds[$sequenceNumber] ?? null;

        if ($existing !== null) {
            if (!$existing['cid']->equals($connectionId) || !\hash_equals($existing['token'], $statelessResetToken)) {
                throw new QuicException('NEW_CONNECTION_ID sequence conflicts with an existing entry', 0x0A);
            }
        } else {
            if ($this->activePeerConnectionId !== null && $this->activePeerConnectionId->equals($connectionId)) {
                throw new QuicException('NEW_CONNECTION_ID reuses an active connection ID for a new sequence', 0x0A);
            }

            foreach ($this->peerConnectionIds as $otherSequence => $entry) {
                if ($otherSequence !== $sequenceNumber && $entry['cid']->equals($connectionId)) {
                    throw new QuicException('NEW_CONNECTION_ID reuses a connection ID with a different sequence', 0x0A);
                }
            }

            $this->peerConnectionIds[$sequenceNumber] = [
                'cid' => $connectionId,
                'token' => $statelessResetToken,
            ];
        }

        $retired = [];

        foreach (\array_keys($this->peerConnectionIds) as $sequence) {
            if ($sequence < $retirePriorTo) {
                unset($this->peerConnectionIds[$sequence]);
                $retired[] = $sequence;
            }
        }

        if ($this->activePeerSequence < $retirePriorTo) {
            $retired[] = $this->activePeerSequence;

            if ($this->peerConnectionIds === []) {
                throw new QuicException('NEW_CONNECTION_ID retire_prior_to retires all available connection IDs', 0x0A);
            }

            $newSequence = (int) \array_key_first($this->peerConnectionIds);
            $newEntry = $this->peerConnectionIds[$newSequence];
            unset($this->peerConnectionIds[$newSequence]);
            $this->activePeerSequence = $newSequence;
            $this->activePeerConnectionId = $newEntry['cid'];
            $this->activePeerToken = $newEntry['token'];
            $this->activePeerChange = [
                'sequence' => $newSequence,
                'connectionId' => $newEntry['cid'],
                'token' => $newEntry['token'],
            ];
        }

        foreach ($retired as $sequence) {
            $this->retiredPeerSequences[] = $sequence;
        }

        while (\count($this->peerConnectionIds) + 1 > $this->activeConnectionIdLimit) {
            $oldestSequence = (int) \array_key_first($this->peerConnectionIds);
            unset($this->peerConnectionIds[$oldestSequence]);
            $this->retiredPeerSequences[] = $oldestSequence;
        }
    }

    /**
     * @return array{oldSequence: int, connectionId: ConnectionId, token: string}|null
     */
    public function rotatePeerConnectionId(): ?array
    {
        $candidates = $this->peerConnectionIds;

        if ($candidates === []) {
            return null;
        }

        \ksort($candidates);
        $newSequence = (int) \array_key_first($candidates);
        $newEntry = $candidates[$newSequence];
        $oldSequence = $this->activePeerSequence;
        $this->activePeerSequence = $newSequence;
        $this->activePeerConnectionId = $newEntry['cid'];
        $this->activePeerToken = $newEntry['token'];
        unset($this->peerConnectionIds[$newSequence]);

        return [
            'oldSequence' => $oldSequence,
            'connectionId' => $newEntry['cid'],
            'token' => $newEntry['token'],
        ];
    }

    /**
     * @return list<int>
     */
    public function takeRetiredPeerSequences(): array
    {
        $sequences = $this->retiredPeerSequences;
        $this->retiredPeerSequences = [];

        return $sequences;
    }

    /**
     * @return array{sequence: int, connectionId: ConnectionId, token: string}|null
     */
    public function takeActivePeerChange(): ?array
    {
        $change = $this->activePeerChange;
        $this->activePeerChange = null;

        return $change;
    }

    public function activePeerToken(): ?string
    {
        return $this->activePeerToken;
    }

    public function applyControlFrame(Frame $frame): bool
    {
        if ($frame instanceof NewConnectionIdFrame) {
            $this->handleNewConnectionId(
                $frame->sequenceNumber,
                $frame->connectionId,
                $frame->statelessResetToken,
                $frame->retirePriorTo,
            );

            return true;
        }

        if ($frame instanceof RetireConnectionIdFrame) {
            $this->retireLocalConnectionId($frame->sequenceNumber);

            return true;
        }

        if ($frame instanceof PathResponseFrame) {
            $this->handlePathResponse($frame->data);

            return true;
        }

        return false;
    }

    public function startPathChallenge(?string $data): string
    {
        $challenge = $data ?? \random_bytes(8);

        if (\strlen($challenge) !== 8) {
            throw new \InvalidArgumentException('PATH_CHALLENGE data must be 8 bytes');
        }

        if ($this->pendingPathChallenge === null) {
            $this->previousPathValidated = $this->pathValidated;
        }

        $this->pendingPathChallenge = $challenge;
        $this->pathValidated = false;

        return $challenge;
    }

    public function pendingPathChallenge(): ?string
    {
        return $this->pendingPathChallenge;
    }

    public function cancelPathChallenge(): void
    {
        if ($this->pendingPathChallenge === null) {
            return;
        }

        $this->pendingPathChallenge = null;

        if ($this->previousPathValidated !== null) {
            $this->pathValidated = $this->previousPathValidated;
            $this->previousPathValidated = null;
        }
    }

    public function handlePathResponse(string $data): void
    {
        if ($this->pendingPathChallenge !== null && \hash_equals($this->pendingPathChallenge, $data)) {
            $this->pathValidated = true;
            $this->pendingPathChallenge = null;
            $this->previousPathValidated = null;
        }
    }

    public function isPathValidated(): bool
    {
        return $this->pathValidated;
    }
}
