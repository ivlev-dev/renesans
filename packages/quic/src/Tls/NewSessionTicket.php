<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;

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
        $total = \strlen($body);
        $offset = 0;

        if ($total < 8) {
            throw new QuicException('Truncated TLS structure');
        }

        /** @var array{1: int} $lifetimeUnpacked */
        $lifetimeUnpacked = \unpack('N', $body, 0) ?: [1 => 0];
        /** @var array{1: int} $ageAddUnpacked */
        $ageAddUnpacked = \unpack('N', $body, 4) ?: [1 => 0];
        $lifetime = $lifetimeUnpacked[1];
        $ageAdd = $ageAddUnpacked[1];
        $offset = 8;

        if ($offset >= $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $nonceLength = \ord($body[$offset++]);

        if ($offset + $nonceLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $nonce = \substr($body, $offset, $nonceLength);
        $offset += $nonceLength;

        if ($offset + 2 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $ticketLength = (\ord($body[$offset]) << 8) | \ord($body[$offset + 1]);
        $offset += 2;

        if ($offset + $ticketLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $ticket = \substr($body, $offset, $ticketLength);
        $offset += $ticketLength;

        if ($offset + 2 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $extensionsLength = (\ord($body[$offset]) << 8) | \ord($body[$offset + 1]);
        $offset += 2;

        if ($offset + $extensionsLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $extensions = ExtensionCodec::decodeAll(\substr($body, $offset, $extensionsLength));
        $offset += $extensionsLength;

        if ($offset !== $total) {
            throw new QuicException('Trailing TLS structure bytes');
        }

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
