<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

final class Transcript
{
    private string $data = '';

    public function update(string $handshakeMessage): void
    {
        $this->data .= $handshakeMessage;
    }

    public function bytes(): string
    {
        return $this->data;
    }

    public function hash(): string
    {
        return Tls13KeySchedule::transcriptHash($this->data);
    }
}
