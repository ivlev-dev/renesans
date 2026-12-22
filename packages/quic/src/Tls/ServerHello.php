<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;

final readonly class ServerHello
{
    public const int LEGACY_VERSION = 0x0303;

    /**
     * @param list<TlsExtension> $extensions
     */
    public function __construct(
        public string $random,
        public string $sessionId = '',
        public int $cipherSuite = ExtensionType::TLS_AES_128_GCM_SHA256,
        public int $compressionMethod = 0,
        public array $extensions = [],
        public int $legacyVersion = self::LEGACY_VERSION,
    ) {
        if (\strlen($this->random) !== 32) {
            throw new InvalidArgumentException('ServerHello random must be 32 bytes');
        }

        if (\strlen($this->sessionId) > 32) {
            throw new InvalidArgumentException('ServerHello session ID must not exceed 32 bytes');
        }

        if ($this->cipherSuite < 0 || $this->cipherSuite > 0xFFFF) {
            throw new InvalidArgumentException('ServerHello cipher suite must be an unsigned 16-bit integer');
        }

        if ($this->compressionMethod < 0 || $this->compressionMethod > 0xFF) {
            throw new InvalidArgumentException('ServerHello compression method must be an unsigned byte');
        }

        if ($this->legacyVersion < 0 || $this->legacyVersion > 0xFFFF) {
            throw new InvalidArgumentException('ServerHello legacy version must be an unsigned 16-bit integer');
        }
    }

    public function toMessage(): HandshakeMessage
    {
        return new HandshakeMessage(HandshakeType::SERVER_HELLO, $this->encodeBody());
    }

    public function encode(): string
    {
        return $this->toMessage()->encode();
    }

    public function encodeBody(): string
    {
        $extensions = ExtensionCodec::encodeAll($this->extensions);

        return \pack('n', $this->legacyVersion)
            . $this->random
            . \pack('C', \strlen($this->sessionId))
            . $this->sessionId
            . \pack('n', $this->cipherSuite)
            . \chr($this->compressionMethod)
            . \pack('n', \strlen($extensions))
            . $extensions;
    }

    public static function fromMessage(HandshakeMessage $message): self
    {
        if ($message->type !== HandshakeType::SERVER_HELLO) {
            throw new QuicException('Expected ServerHello handshake message');
        }

        return self::decodeBody($message->body);
    }

    public static function decodeBody(string $body): self
    {
        $total = \strlen($body);
        $offset = 0;

        if ($offset + 2 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $legacyVersion = (\ord($body[$offset]) << 8) | \ord($body[$offset + 1]);
        $offset += 2;

        if ($offset + 32 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $random = \substr($body, $offset, 32);
        $offset += 32;

        if ($offset >= $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $sessionIdLength = \ord($body[$offset++]);

        if ($offset + $sessionIdLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $sessionId = \substr($body, $offset, $sessionIdLength);
        $offset += $sessionIdLength;

        if (\strlen($sessionId) > 32) {
            throw new QuicException('ServerHello session ID exceeds 32 bytes');
        }

        if ($offset + 3 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $cipherSuite = (\ord($body[$offset]) << 8) | \ord($body[$offset + 1]);
        $compressionMethod = \ord($body[$offset + 2]);
        $offset += 3;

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

        return new self($random, $sessionId, $cipherSuite, $compressionMethod, $extensions, $legacyVersion);
    }

    public function extension(int $type): ?string
    {
        return ExtensionCodec::find($this->extensions, $type);
    }

    public function selectedVersion(): ?int
    {
        $data = $this->extension(ExtensionType::SUPPORTED_VERSIONS);

        return $data === null ? null : Tls13Extensions::parseServerSupportedVersion($data);
    }

    public function x25519KeyShare(): ?string
    {
        $data = $this->extension(ExtensionType::KEY_SHARE);

        return $data === null ? null : Tls13Extensions::parseServerX25519KeyShare($data);
    }
}
