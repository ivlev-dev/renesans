<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

final readonly class ClientHello
{
    public const int LEGACY_VERSION = 0x0303;

    /**
     * @param list<int> $cipherSuites
     * @param list<TlsExtension> $extensions
     */
    public function __construct(
        public string $random,
        public string $sessionId = '',
        public array $cipherSuites = [ExtensionType::TLS_AES_128_GCM_SHA256],
        public string $compressionMethods = "\0",
        public array $extensions = [],
        public int $legacyVersion = self::LEGACY_VERSION,
    ) {
        if (\strlen($this->random) !== 32) {
            throw new InvalidArgumentException('ClientHello random must be 32 bytes');
        }

        if (\strlen($this->sessionId) > 32) {
            throw new InvalidArgumentException('ClientHello session ID must not exceed 32 bytes');
        }

        if (\strlen($this->compressionMethods) < 1 || \strlen($this->compressionMethods) > 255) {
            throw new InvalidArgumentException('ClientHello compression methods length must be 1..255');
        }

        if ($this->cipherSuites === []) {
            throw new InvalidArgumentException('ClientHello must advertise at least one cipher suite');
        }

        foreach ($this->cipherSuites as $suite) {
            if ($suite < 0 || $suite > 0xFFFF) {
                throw new InvalidArgumentException('Cipher suite must be an unsigned 16-bit integer');
            }
        }

        if ($legacyVersion < 0 || $legacyVersion > 0xFFFF) {
            throw new InvalidArgumentException('ClientHello legacy version must be an unsigned 16-bit integer');
        }
    }

    public function toMessage(): HandshakeMessage
    {
        return new HandshakeMessage(HandshakeType::CLIENT_HELLO, $this->encodeBody());
    }

    public function encode(): string
    {
        return $this->toMessage()->encode();
    }

    public function encodeBody(): string
    {
        $suites = '';

        foreach ($this->cipherSuites as $suite) {
            $suites .= \pack('n', $suite);
        }

        $extensions = ExtensionCodec::encodeAll($this->extensions);

        return \pack('n', $this->legacyVersion)
            . $this->random
            . \pack('C', \strlen($this->sessionId))
            . $this->sessionId
            . \pack('n', \strlen($suites))
            . $suites
            . \pack('C', \strlen($this->compressionMethods))
            . $this->compressionMethods
            . \pack('n', \strlen($extensions))
            . $extensions;
    }

    public static function fromMessage(HandshakeMessage $message): self
    {
        if ($message->type !== HandshakeType::CLIENT_HELLO) {
            throw new QuicException('Expected ClientHello handshake message');
        }

        return self::decodeBody($message->body);
    }

    public static function decodeBody(string $body): self
    {
        $reader = new TlsReader($body);
        $legacyVersion = $reader->readUint16();
        $random = $reader->read(32);
        $sessionId = $reader->readVector8();

        if (\strlen($sessionId) > 32) {
            throw new QuicException('ClientHello session ID exceeds 32 bytes');
        }

        $suiteReader = new TlsReader($reader->readVector16());
        $cipherSuites = [];

        while ($suiteReader->remaining() > 0) {
            $cipherSuites[] = $suiteReader->readUint16();
        }

        $compressionMethods = $reader->readVector8();
        $extensions = ExtensionCodec::decodeAll($reader->readVector16());
        $reader->assertEnd();

        return new self($random, $sessionId, $cipherSuites, $compressionMethods, $extensions, $legacyVersion);
    }

    public function extension(int $type): ?string
    {
        return ExtensionCodec::find($this->extensions, $type);
    }

    public function x25519KeyShare(): ?string
    {
        $data = $this->extension(ExtensionType::KEY_SHARE);

        return $data === null ? null : Tls13Extensions::parseClientX25519KeyShare($data);
    }

    /**
     * @return list<int>
     */
    public function supportedVersions(): array
    {
        $data = $this->extension(ExtensionType::SUPPORTED_VERSIONS);

        return $data === null ? [] : Tls13Extensions::parseClientSupportedVersions($data);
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
