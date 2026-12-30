<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final class HandshakeBuffer
{
    public const int DEFAULT_MAX_MESSAGE_BYTES = 65_536;
    public const int DEFAULT_MAX_BUFFER_BYTES = 65_536;
    private const int ERROR_CRYPTO_BUFFER_EXCEEDED = 0x0D;

    private string $buffer = '';

    public function __construct(
        private readonly int $maxMessageBytes = self::DEFAULT_MAX_MESSAGE_BYTES,
        private readonly int $maxBufferBytes = self::DEFAULT_MAX_BUFFER_BYTES,
    ) {
    }

    /**
     * @return list<HandshakeMessage>
     */
    public function push(string $data): array
    {
        if (\strlen($this->buffer) + \strlen($data) > $this->maxBufferBytes) {
            throw new QuicException('TLS handshake buffer exceeds configured limit', self::ERROR_CRYPTO_BUFFER_EXCEEDED);
        }

        $this->buffer .= $data;
        $messages = [];
        $offset = 0;
        $length = \strlen($this->buffer);

        while ($length - $offset >= 4) {
            $bodyLength = (\ord($this->buffer[$offset + 1]) << 16)
                | (\ord($this->buffer[$offset + 2]) << 8)
                | \ord($this->buffer[$offset + 3]);

            if ($bodyLength > $this->maxMessageBytes) {
                throw new QuicException('TLS handshake message exceeds configured limit', self::ERROR_CRYPTO_BUFFER_EXCEEDED);
            }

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
