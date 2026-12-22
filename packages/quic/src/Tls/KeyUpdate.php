<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final readonly class KeyUpdate
{
    public function __construct(public bool $requestPeerUpdate = false)
    {
    }

    public function toMessage(): HandshakeMessage
    {
        return new HandshakeMessage(
            HandshakeType::KEY_UPDATE,
            \pack('C', $this->requestPeerUpdate ? 1 : 0),
        );
    }

    public function encode(): string
    {
        return $this->toMessage()->encode();
    }

    public static function fromMessage(HandshakeMessage $message): self
    {
        if ($message->type !== HandshakeType::KEY_UPDATE) {
            throw new QuicException('Expected KeyUpdate handshake message');
        }

        $body = $message->body;

        if (\strlen($body) !== 1) {
            throw new QuicException('Invalid KeyUpdate message length');
        }

        $value = \ord($body[0]);

        if ($value !== 0 && $value !== 1) {
            throw new QuicException('Invalid KeyUpdate request_update value');
        }

        return new self($value === 1);
    }
}
