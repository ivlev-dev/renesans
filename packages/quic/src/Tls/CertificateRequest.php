<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

final readonly class CertificateRequest
{
    /**
     * @param list<TlsExtension> $extensions
     */
    public function __construct(
        public string $context = '',
        public array $extensions = [],
    ) {
        if (\strlen($this->context) > 255) {
            throw new \InvalidArgumentException('Certificate request context must not exceed 255 bytes');
        }
    }

    public static function default(): self
    {
        return new self('', [
            Tls13Extensions::signatureAlgorithms(TlsSignature::supportedSchemes()),
        ]);
    }

    public function toMessage(): HandshakeMessage
    {
        return new HandshakeMessage(HandshakeType::CERTIFICATE_REQUEST, $this->encodeBody());
    }

    public function encode(): string
    {
        return $this->toMessage()->encode();
    }

    public function encodeBody(): string
    {
        $extensions = ExtensionCodec::encodeAll($this->extensions);

        return \pack('C', \strlen($this->context)) . $this->context
            . \pack('n', \strlen($extensions)) . $extensions;
    }

    public static function fromMessage(HandshakeMessage $message): self
    {
        if ($message->type !== HandshakeType::CERTIFICATE_REQUEST) {
            throw new QuicException('Expected CertificateRequest handshake message');
        }

        return self::decodeBody($message->body);
    }

    public static function decodeBody(string $body): self
    {
        $reader = new TlsReader($body);
        $context = $reader->readVector8();
        $extensions = ExtensionCodec::decodeAll($reader->readVector16());
        $reader->assertEnd();

        return new self($context, $extensions);
    }

    /**
     * @return list<int>
     */
    public function signatureAlgorithms(): array
    {
        $data = ExtensionCodec::find($this->extensions, ExtensionType::SIGNATURE_ALGORITHMS);

        if ($data === null) {
            return [];
        }

        $reader = new TlsReader($data);
        $list = new TlsReader($reader->readVector16());
        $reader->assertEnd();
        $result = [];

        while ($list->remaining() > 0) {
            $result[] = $list->readUint16();
        }

        return $result;
    }
}
