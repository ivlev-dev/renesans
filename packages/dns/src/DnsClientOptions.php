<?php

declare(strict_types=1);

namespace Renesans\Dns;

final readonly class DnsClientOptions
{
    public function __construct(
        public float $timeout = 2.0,
        public int $retries = 1,
        public int $udpPayloadSize = 1232,
        public bool $useEdns = true,
        public bool $tcpFallbackOnTruncated = true,
        public int $port = 53,
    ) {
        if (!\is_finite($timeout) || $timeout <= 0.0) {
            throw new \InvalidArgumentException('Timeout must be a positive finite number');
        }

        if ($retries < 0) {
            throw new \InvalidArgumentException('Retries must not be negative');
        }

        if ($udpPayloadSize < 0 || $udpPayloadSize > 65535) {
            throw new \InvalidArgumentException('UDP payload size must be between 0 and 65535');
        }

        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('Port must be between 1 and 65535');
        }
    }
}
