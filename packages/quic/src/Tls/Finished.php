<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;

final readonly class Finished
{
    public function __construct(public string $verifyData)
    {
        if (\strlen($this->verifyData) !== Tls13KeySchedule::HASH_LENGTH) {
            throw new InvalidArgumentException('SHA-256 Finished verify_data must be 32 bytes');
        }
    }

    public function toMessage(): HandshakeMessage
    {
        return new HandshakeMessage(HandshakeType::FINISHED, $this->verifyData);
    }

    public function encode(): string
    {
        return $this->toMessage()->encode();
    }

    public static function fromMessage(HandshakeMessage $message): self
    {
        if ($message->type !== HandshakeType::FINISHED) {
            throw new QuicException('Expected Finished handshake message');
        }

        try {
            return new self($message->body);
        } catch (InvalidArgumentException $exception) {
            throw new QuicException($exception->getMessage(), 0x132);
        }
    }
}
