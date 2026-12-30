<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

interface SessionTicketStorage
{
    /**
     * @return array{psk: string, maxEarlyData: int, expiresAt: int, issuedAt: int, ageAdd: int, earlyDataUsed: bool}|null
     */
    public function get(string $ticket): ?array;

    /**
     * @param array{psk: string, maxEarlyData: int, expiresAt: int, issuedAt: int, ageAdd: int, earlyDataUsed: bool} $entry
     */
    public function put(string $ticket, array $entry): void;

    public function delete(string $ticket): void;
}
