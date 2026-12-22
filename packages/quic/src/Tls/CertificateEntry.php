<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

final readonly class CertificateEntry
{
    /**
     * @param list<TlsExtension> $extensions
     */
    public function __construct(
        public string $certificate,
        public array $extensions = [],
    ) {
    }

    public function encode(): string
    {
        $certificateLength = \strlen($this->certificate);

        if ($certificateLength > 0xFF_FFFF) {
            throw new QuicException('Certificate data exceeds 24-bit length');
        }

        $extensions = ExtensionCodec::encodeAll($this->extensions);

        return \chr(($certificateLength >> 16) & 0xFF)
            . \chr(($certificateLength >> 8) & 0xFF)
            . \chr($certificateLength & 0xFF)
            . $this->certificate
            . \pack('n', \strlen($extensions))
            . $extensions;
    }

    public static function decode(TlsReader $reader): self
    {
        $certificate = $reader->readVector24();
        $extensions = ExtensionCodec::decodeAll($reader->readVector16());

        return new self($certificate, $extensions);
    }
}
