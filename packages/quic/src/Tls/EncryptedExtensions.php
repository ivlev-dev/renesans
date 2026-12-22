<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final readonly class EncryptedExtensions
{
    /**
     * @param list<TlsExtension> $extensions
     */
    public function __construct(public array $extensions = [])
    {
    }

    public function toMessage(): HandshakeMessage
    {
        return new HandshakeMessage(HandshakeType::ENCRYPTED_EXTENSIONS, $this->encodeBody());
    }

    public function encode(): string
    {
        return $this->toMessage()->encode();
    }

    public function encodeBody(): string
    {
        $extensions = $this->extensions === [] ? '' : ExtensionCodec::encodeAll($this->extensions);

        return \pack('n', \strlen($extensions)) . $extensions;
    }

    public static function fromMessage(HandshakeMessage $message): self
    {
        if ($message->type !== HandshakeType::ENCRYPTED_EXTENSIONS) {
            throw new QuicException('Expected EncryptedExtensions handshake message');
        }

        return self::decodeBody($message->body);
    }

    public static function decodeBody(string $body): self
    {
        $total = \strlen($body);

        if ($total < 2) {
            throw new QuicException('Truncated TLS structure');
        }

        $length = (\ord($body[0]) << 8) | \ord($body[1]);

        if (2 + $length > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        if (2 + $length !== $total) {
            throw new QuicException('Trailing TLS structure bytes');
        }

        return new self(ExtensionCodec::decodeAll(\substr($body, 2, $length)));
    }

    public function extension(int $type): ?string
    {
        return ExtensionCodec::find($this->extensions, $type);
    }

    /**
     * @return list<string>
     */
    public function alpnProtocols(): array
    {
        $data = $this->extension(ExtensionType::ALPN);

        return $data === null ? [] : Tls13Extensions::parseAlpn($data);
    }
}
