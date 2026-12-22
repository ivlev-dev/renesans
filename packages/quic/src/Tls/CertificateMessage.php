<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

final readonly class CertificateMessage
{
    /**
     * @param list<CertificateEntry> $entries
     */
    public function __construct(
        public array $entries = [],
        public string $requestContext = '',
    ) {
        if (\strlen($this->requestContext) > 255) {
            throw new InvalidArgumentException('Certificate request context must not exceed 255 bytes');
        }
    }

    public function toMessage(): HandshakeMessage
    {
        return new HandshakeMessage(HandshakeType::CERTIFICATE, $this->encodeBody());
    }

    public function encode(): string
    {
        return $this->toMessage()->encode();
    }

    public function encodeBody(): string
    {
        $entries = '';

        foreach ($this->entries as $entry) {
            $entries .= $entry->encode();
        }

        $entriesLength = \strlen($entries);

        if ($entriesLength > 0xFF_FFFF) {
            throw new QuicException('Certificate list exceeds 24-bit length');
        }

        return \pack('C', \strlen($this->requestContext))
            . $this->requestContext
            . \chr(($entriesLength >> 16) & 0xFF)
            . \chr(($entriesLength >> 8) & 0xFF)
            . \chr($entriesLength & 0xFF)
            . $entries;
    }

    public static function fromMessage(HandshakeMessage $message): self
    {
        if ($message->type !== HandshakeType::CERTIFICATE) {
            throw new QuicException('Expected Certificate handshake message');
        }

        return self::decodeBody($message->body);
    }

    public static function decodeBody(string $body): self
    {
        $reader = new TlsReader($body);
        $requestContext = $reader->readVector8();
        $listReader = new TlsReader($reader->readVector24());
        $reader->assertEnd();
        $entries = [];

        while ($listReader->remaining() > 0) {
            $entries[] = CertificateEntry::decode($listReader);
        }

        return new self($entries, $requestContext);
    }
}
