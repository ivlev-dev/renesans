<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;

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
        $cipherSuites = $this->cipherSuites;

        if (\count($cipherSuites) === 1) {
            $suites = \pack('n', $cipherSuites[0]);
        } else {
            $suites = '';

            foreach ($cipherSuites as $suite) {
                $suites .= \pack('n', $suite);
            }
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
            throw new QuicException('ClientHello session ID exceeds 32 bytes');
        }

        if ($offset + 2 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $suiteLength = (\ord($body[$offset]) << 8) | \ord($body[$offset + 1]);
        $offset += 2;

        if ($offset + $suiteLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $suiteEnd = $offset + $suiteLength;
        $cipherSuites = [];

        while ($offset < $suiteEnd) {
            if ($offset + 2 > $suiteEnd) {
                throw new QuicException('Truncated TLS structure');
            }

            $cipherSuites[] = (\ord($body[$offset]) << 8) | \ord($body[$offset + 1]);
            $offset += 2;
        }

        if ($offset >= $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $compressionLength = \ord($body[$offset++]);

        if ($offset + $compressionLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $compressionMethods = \substr($body, $offset, $compressionLength);
        $offset += $compressionLength;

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

        if ($legacyVersion !== self::LEGACY_VERSION) {
            throw new QuicException('ClientHello legacy version must be TLS 1.2');
        }

        if ($compressionMethods !== "\0") {
            throw new QuicException('ClientHello compression methods must only contain null');
        }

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

    /**
     * @return list<int>
     */
    public function signatureAlgorithms(): array
    {
        $data = $this->extension(ExtensionType::SIGNATURE_ALGORITHMS);

        if ($data === null) {
            return [];
        }

        $total = \strlen($data);

        if ($total < 2) {
            throw new QuicException('Truncated TLS structure');
        }

        $listLength = (\ord($data[0]) << 8) | \ord($data[1]);

        if (2 + $listLength !== $total || $listLength % 2 !== 0) {
            throw new QuicException('Invalid signature_algorithms extension');
        }

        $algorithms = [];

        for ($offset = 2; $offset < $total; $offset += 2) {
            $algorithms[] = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
        }

        return $algorithms;
    }

    /**
     * @return list<int>
     */
    public function pskKeyExchangeModes(): array
    {
        $data = $this->extension(ExtensionType::PSK_KEY_EXCHANGE_MODES);

        if ($data === null || $data === '') {
            return [];
        }

        $length = \ord($data[0]);

        if (1 + $length !== \strlen($data)) {
            throw new QuicException('Invalid psk_key_exchange_modes extension');
        }

        $modes = [];

        for ($offset = 1; $offset <= $length; $offset++) {
            $modes[] = \ord($data[$offset]);
        }

        return $modes;
    }
}
