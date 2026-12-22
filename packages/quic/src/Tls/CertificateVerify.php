<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;

final readonly class CertificateVerify
{
    public const int RSA_PSS_RSAE_SHA256 = 0x0804;
    public const int ECDSA_SECP256R1_SHA256 = 0x0403;
    public const int ED25519 = 0x0807;
    public const int RSA_PSS_RSAE_SHA384 = 0x0805;
    public const int ECDSA_SECP384R1_SHA384 = 0x0503;
    public const int RSA_PSS_PSS_SHA256 = 0x0809;
    public const int RSA_PSS_PSS_SHA384 = 0x080A;

    public function __construct(
        public int $signatureScheme,
        public string $signature,
    ) {
        if ($this->signatureScheme < 0 || $this->signatureScheme > 0xFFFF) {
            throw new InvalidArgumentException('CertificateVerify signature scheme must be unsigned 16-bit');
        }

        if (\strlen($this->signature) > 0xFFFF) {
            throw new InvalidArgumentException('CertificateVerify signature exceeds 65535 bytes');
        }
    }

    public static function signingContent(string $transcriptHash, bool $server = true): string
    {
        if (\strlen($transcriptHash) !== 32) {
            throw new InvalidArgumentException('CertificateVerify transcript hash must be 32 bytes');
        }

        static $serverPrefix = null;
        static $clientPrefix = null;

        if ($server) {
            $serverPrefix ??= \str_repeat("\x20", 64) . "TLS 1.3, server CertificateVerify\0";

            return $serverPrefix . $transcriptHash;
        }

        $clientPrefix ??= \str_repeat("\x20", 64) . "TLS 1.3, client CertificateVerify\0";

        return $clientPrefix . $transcriptHash;
    }

    public function toMessage(): HandshakeMessage
    {
        return new HandshakeMessage(HandshakeType::CERTIFICATE_VERIFY, $this->encodeBody());
    }

    public function encode(): string
    {
        return $this->toMessage()->encode();
    }

    public function encodeBody(): string
    {
        return \pack('n', $this->signatureScheme)
            . \pack('n', \strlen($this->signature))
            . $this->signature;
    }

    public static function fromMessage(HandshakeMessage $message): self
    {
        if ($message->type !== HandshakeType::CERTIFICATE_VERIFY) {
            throw new QuicException('Expected CertificateVerify handshake message');
        }

        return self::decodeBody($message->body);
    }

    public static function decodeBody(string $body): self
    {
        $total = \strlen($body);

        if ($total < 4) {
            throw new QuicException('Truncated TLS structure');
        }

        $scheme = (\ord($body[0]) << 8) | \ord($body[1]);
        $signatureLength = (\ord($body[2]) << 8) | \ord($body[3]);

        if (4 + $signatureLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        if (4 + $signatureLength !== $total) {
            throw new QuicException('Trailing TLS structure bytes');
        }

        return new self($scheme, \substr($body, 4, $signatureLength));
    }
}
