<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;

final readonly class CertificateMessage
{
    private const int MAX_ENTRIES = 16;
    private const int MAX_CERTIFICATE_BYTES = 65_536;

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
            . \substr(\pack('N', $entriesLength), 1)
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
        $total = \strlen($body);
        $offset = 0;

        if ($offset >= $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $contextLength = \ord($body[$offset++]);

        if ($offset + $contextLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $requestContext = \substr($body, $offset, $contextLength);
        $offset += $contextLength;

        if ($offset + 3 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $listLength = (\ord($body[$offset]) << 16)
            | (\ord($body[$offset + 1]) << 8)
            | \ord($body[$offset + 2]);
        $offset += 3;

        if ($offset + $listLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $listEnd = $offset + $listLength;

        if ($listEnd !== $total) {
            throw new QuicException('Trailing TLS structure bytes');
        }

        $entries = [];

        while ($offset < $listEnd) {
            if ($offset + 3 > $listEnd) {
                throw new QuicException('Truncated TLS structure');
            }

            $certificateLength = (\ord($body[$offset]) << 16)
                | (\ord($body[$offset + 1]) << 8)
                | \ord($body[$offset + 2]);
            $offset += 3;

            if ($offset + $certificateLength > $listEnd) {
                throw new QuicException('Truncated TLS structure');
            }

            if ($certificateLength === 0 || $certificateLength > self::MAX_CERTIFICATE_BYTES) {
                throw new QuicException('Certificate entry size is out of range');
            }

            if (\count($entries) >= self::MAX_ENTRIES) {
                throw new QuicException('Certificate message contains too many entries');
            }

            $certificate = \substr($body, $offset, $certificateLength);
            $offset += $certificateLength;

            if ($offset + 2 > $listEnd) {
                throw new QuicException('Truncated TLS structure');
            }

            $extensionsLength = (\ord($body[$offset]) << 8) | \ord($body[$offset + 1]);
            $offset += 2;

            if ($offset + $extensionsLength > $listEnd) {
                throw new QuicException('Truncated TLS structure');
            }

            $entries[] = new CertificateEntry(
                $certificate,
                ExtensionCodec::decodeAll(\substr($body, $offset, $extensionsLength)),
            );
            $offset += $extensionsLength;
        }

        return new self($entries, $requestContext);
    }
}
