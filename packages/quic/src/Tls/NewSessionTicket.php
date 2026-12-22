<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

final readonly class NewSessionTicket
{
    /**
     * @param list<TlsExtension> $extensions
     */
    public function __construct(
        public int $lifetime = 86_400,
        public int $ageAdd = 0,
        public string $nonce = '',
        public string $ticket = '',
        public array $extensions = [],
    ) {
        if ($this->lifetime < 0 || $this->lifetime > 0xFFFF_FFFF) {
            throw new InvalidArgumentException('NewSessionTicket lifetime is out of range');
        }

        if ($this->ageAdd < 0 || $this->ageAdd > 0xFFFF_FFFF) {
            throw new InvalidArgumentException('NewSessionTicket age_add is out of range');
        }

        if (\strlen($this->nonce) > 255) {
            throw new InvalidArgumentException('NewSessionTicket nonce exceeds 255 bytes');
        }

        if (\strlen($this->ticket) > 0xFFFF) {
            throw new InvalidArgumentException('NewSessionTicket ticket exceeds 65535 bytes');
        }
    }

    public function toMessage(): HandshakeMessage
    {
        return new HandshakeMessage(HandshakeType::NEW_SESSION_TICKET, $this->encodeBody());
    }

    public function encode(): string
    {
        return $this->toMessage()->encode();
    }

    public function encodeBody(): string
    {
        $extensions = ExtensionCodec::encodeAll($this->extensions);

        return \pack('N', $this->lifetime)
            . \pack('N', $this->ageAdd)
            . \pack('C', \strlen($this->nonce)) . $this->nonce
            . \pack('n', \strlen($this->ticket)) . $this->ticket
            . \pack('n', \strlen($extensions)) . $extensions;
    }

    public static function fromMessage(HandshakeMessage $message): self
    {
        if ($message->type !== HandshakeType::NEW_SESSION_TICKET) {
            throw new QuicException('Expected NewSessionTicket handshake message');
        }

        return self::decodeBody($message->body);
    }

    public static function decodeBody(string $body): self
    {
        $reader = new TlsReader($body);
        $lifetime = $reader->readUint32();
        $ageAdd = $reader->readUint32();
        $nonce = $reader->readVector8();
        $ticket = $reader->readVector16();
        $extensions = ExtensionCodec::decodeAll($reader->readVector16());
        $reader->assertEnd();

        return new self($lifetime, $ageAdd, $nonce, $ticket, $extensions);
    }

    public function maxEarlyDataSize(): int
    {
        $data = ExtensionCodec::find($this->extensions, ExtensionType::EARLY_DATA);

        if ($data === null || \strlen($data) !== 4) {
            return 0;
        }

        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('N', $data) ?: [1 => 0];

        return $unpacked[1];
    }
}
