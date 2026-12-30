<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final class Transcript
{
    public const int DEFAULT_MAX_BYTES = 262_144;
    private const int ERROR_CRYPTO_BUFFER_EXCEEDED = 0x0D;

    private string $data = '';

    public function __construct(private readonly int $maxBytes = self::DEFAULT_MAX_BYTES)
    {
    }

    public function update(string $handshakeMessage): void
    {
        if (\strlen($this->data) + \strlen($handshakeMessage) > $this->maxBytes) {
            throw new QuicException('TLS transcript exceeds configured limit', self::ERROR_CRYPTO_BUFFER_EXCEEDED);
        }

        $this->data .= $handshakeMessage;
    }

    public function bytes(): string
    {
        return $this->data;
    }

    public function hash(): string
    {
        return \hash('sha256', $this->data, true);
    }
}
