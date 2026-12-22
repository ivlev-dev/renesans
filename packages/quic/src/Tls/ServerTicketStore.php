<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

final class ServerTicketStore
{
    /** @var array<string, array{psk: string, expiresAt: int, maxEarlyData: int, earlyDataUsed: bool}> */
    private array $tickets = [];

    public function store(string $ticket, string $psk, int $lifetime, int $maxEarlyData = 0): void
    {
        if ($ticket === '' || \strlen($psk) !== 32) {
            throw new \InvalidArgumentException('Invalid session ticket or PSK');
        }

        $this->tickets[$ticket] = [
            'psk' => $psk,
            'expiresAt' => \time() + \max(0, $lifetime),
            'maxEarlyData' => \max(0, $maxEarlyData),
            'earlyDataUsed' => false,
        ];
    }

    /**
     * @return array{psk: string, maxEarlyData: int}|null
     */
    public function get(string $ticket): ?array
    {
        $entry = $this->tickets[$ticket] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAt'] < \time()) {
            unset($this->tickets[$ticket]);

            return null;
        }

        return ['psk' => $entry['psk'], 'maxEarlyData' => $entry['maxEarlyData']];
    }

    public function remove(string $ticket): void
    {
        unset($this->tickets[$ticket]);
    }

    /**
     * Atomically consumes the single allowed 0-RTT use of a ticket.
     *
     * 1-RTT PSK resumption remains available after this call; only early data
     * is rejected on replay.
     */
    public function consumeEarlyData(string $ticket): bool
    {
        $entry = $this->tickets[$ticket] ?? null;

        if ($entry === null) {
            return false;
        }

        if ($entry['expiresAt'] < \time()) {
            unset($this->tickets[$ticket]);

            return false;
        }

        if ($entry['maxEarlyData'] <= 0 || $entry['earlyDataUsed']) {
            return false;
        }

        $this->tickets[$ticket]['earlyDataUsed'] = true;

        return true;
    }
}
