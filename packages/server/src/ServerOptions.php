<?php

declare(strict_types=1);

namespace Renesans\Server;

final class ServerOptions
{
    public function __construct(
        public readonly int $backlog = 511,
        public readonly int $maxConnections = 10000,
        public readonly float $readTimeout = 15.0,
        public readonly float $writeTimeout = 30.0,
        public readonly int $readChunkSize = 65536,
        public readonly bool $reusePort = false,
        public readonly ?TlsOptions $tls = null,
        public readonly float $idleTimeout = 60.0,
    ) {
        if ($this->backlog < 0) {
            throw new \InvalidArgumentException('Backlog must be greater than or equal to zero');
        }

        if ($this->maxConnections < 1) {
            throw new \InvalidArgumentException('Max connections must be at least 1');
        }

        self::validateTimeout($this->readTimeout, 'Read timeout');
        self::validateTimeout($this->writeTimeout, 'Write timeout');
        self::validateTimeout($this->idleTimeout, 'Idle timeout');

        if ($this->readChunkSize < 1) {
            throw new \InvalidArgumentException('Read chunk size must be at least 1');
        }
    }

    private static function validateTimeout(float $value, string $name): void
    {
        if (!\is_finite($value) || $value < 0.0) {
            throw new \InvalidArgumentException($name . ' must be a finite non-negative number');
        }
    }
}
