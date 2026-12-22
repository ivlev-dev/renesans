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
    ) {
        if ($this->ticket === '' || \strlen($this->psk) !== 32) {
            throw new \InvalidArgumentException('Invalid resumption ticket or PSK');
        }

        if ($this->maxEarlyDataSize < 0) {
            throw new \InvalidArgumentException('maxEarlyDataSize must not be negative');
        }
    }
}
