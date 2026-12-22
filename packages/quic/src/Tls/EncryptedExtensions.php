<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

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
        $extensions = ExtensionCodec::encodeAll($this->extensions);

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
        $reader = new TlsReader($body);
        $extensions = ExtensionCodec::decodeAll($reader->readVector16());
        $reader->assertEnd();

        return new self($extensions);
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
