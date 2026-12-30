<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\Transport\TransportParameters;

final readonly class ClientResumptionTicket
{
    public function __construct(
        public string $ticket,
        public string $psk,
        public int $maxEarlyDataSize = 0,
        public ?TransportParameters $serverTransportParameters = null,
        public int $ageAdd = 0,
        public ?int $expiresAt = null,
        public ?int $issuedAt = null,
    ) {
        if ($this->ticket === '' || \strlen($this->psk) !== 32) {
            throw new \InvalidArgumentException('Invalid resumption ticket or PSK');
        }

        if ($this->maxEarlyDataSize < 0) {
            throw new \InvalidArgumentException('maxEarlyDataSize must not be negative');
        }

        if ($this->ageAdd < 0 || $this->ageAdd > 0xFFFF_FFFF) {
            throw new \InvalidArgumentException('ageAdd is out of range');
        }
    }

    public function obfuscatedAge(?int $now = null): int
    {
        $now ??= \time();

        if ($this->issuedAt === null) {
            return $this->ageAdd;
        }

        $elapsedMs = \max(0, $now - $this->issuedAt) * 1000;

        return (($elapsedMs & 0xFFFF_FFFF) + $this->ageAdd) & 0xFFFF_FFFF;
    }

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt !== null && ($now ?? \time()) >= $this->expiresAt;
    }
}
