<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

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
        $total = \strlen($body);

        if ($total < 1) {
            throw new QuicException('Truncated TLS structure');
        }

        $contextLength = \ord($body[0]);
        $offset = 1;

        if ($offset + $contextLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $context = \substr($body, $offset, $contextLength);
        $offset += $contextLength;

        if ($offset + 2 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $extensionsLength = (\ord($body[$offset]) << 8) | \ord($body[$offset + 1]);
        $offset += 2;

        if ($offset + $extensionsLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        if ($offset + $extensionsLength !== $total) {
            throw new QuicException('Trailing TLS structure bytes');
        }

        return new self($context, ExtensionCodec::decodeAll(\substr($body, $offset, $extensionsLength)));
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

        $total = \strlen($data);

        if ($total < 2) {
            throw new QuicException('Truncated TLS structure');
        }

        $listLength = (\ord($data[0]) << 8) | \ord($data[1]);

        if (2 + $listLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        if (2 + $listLength !== $total) {
            throw new QuicException('Trailing TLS structure bytes');
        }

        $result = [];
        $offset = 2;
        $end = $offset + $listLength;

        while ($offset < $end) {
            if ($offset + 2 > $end) {
                throw new QuicException('Truncated TLS structure');
            }

            $result[] = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
            $offset += 2;
        }

        return $result;
    }
}
