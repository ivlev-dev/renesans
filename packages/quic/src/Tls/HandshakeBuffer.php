<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

final class HandshakeBuffer
{
    private string $buffer = '';

    /**
     * @return list<HandshakeMessage>
     */
    public function push(string $data): array
    {
        $this->buffer .= $data;
        $messages = [];
        $offset = 0;
        $length = \strlen($this->buffer);

        while ($length - $offset >= 4) {
            $bodyLength = (\ord($this->buffer[$offset + 1]) << 16)
                | (\ord($this->buffer[$offset + 2]) << 8)
                | \ord($this->buffer[$offset + 3]);

            if ($length - $offset < 4 + $bodyLength) {
                break;
            }

            $messages[] = HandshakeMessage::decode($this->buffer, $offset);
        }

        if ($offset > 0) {
            $this->buffer = \substr($this->buffer, $offset);
        }

        return $messages;
    }

    public function bufferedBytes(): int
    {
        return \strlen($this->buffer);
    }
}
