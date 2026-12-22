<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\ConnectionId;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\NewConnectionIdFrame;
use Renesans\Quic\Frame\PathResponseFrame;
use Renesans\Quic\Frame\RetireConnectionIdFrame;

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

    private ?string $pendingPathChallenge = null;

    private bool $pathValidated = false;

    public function registerLocalConnectionId(int $sequence, ConnectionId $connectionId): void
    {
        $this->localConnectionIds[$sequence] = $connectionId;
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

    public function handleNewConnectionId(
        int $sequenceNumber,
        ConnectionId $connectionId,
        string $statelessResetToken,
        int $retirePriorTo,
    ): void {
        if (!isset($this->peerConnectionIds[$sequenceNumber])) {
            $this->peerConnectionIds[$sequenceNumber] = [
                'cid' => $connectionId,
                'token' => $statelessResetToken,
            ];
        }

        foreach (\array_keys($this->peerConnectionIds) as $sequence) {
            if ($sequence < $retirePriorTo) {
                unset($this->peerConnectionIds[$sequence]);
            }
        }
    }

    /**
     * @return array{oldSequence: int, connectionId: ConnectionId}|null
     */
    public function rotatePeerConnectionId(): ?array
    {
        $candidates = [];

        foreach ($this->peerConnectionIds as $sequence => $entry) {
            if ($sequence !== $this->activePeerSequence) {
                $candidates[$sequence] = $entry;
            }
        }

        if ($candidates === []) {
            return null;
        }

        \ksort($candidates);
        $newSequence = (int) \array_key_first($candidates);
        $newEntry = $candidates[$newSequence];
        $oldSequence = $this->activePeerSequence;
        $this->activePeerSequence = $newSequence;
        unset($this->peerConnectionIds[$newSequence]);

        return ['oldSequence' => $oldSequence, 'connectionId' => $newEntry['cid']];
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

        $this->pendingPathChallenge = $challenge;
        $this->pathValidated = false;

        return $challenge;
    }

    public function handlePathResponse(string $data): void
    {
        if ($this->pendingPathChallenge !== null && \hash_equals($this->pendingPathChallenge, $data)) {
            $this->pathValidated = true;
            $this->pendingPathChallenge = null;
        }
    }

    public function isPathValidated(): bool
    {
        return $this->pathValidated;
    }
}
