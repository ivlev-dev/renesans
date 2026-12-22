<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

final class Tls13Extensions
{
    public static function supportedVersionsClient(): TlsExtension
    {
        return new TlsExtension(
            ExtensionType::SUPPORTED_VERSIONS,
            \pack('C', 2) . \pack('n', ExtensionType::VERSION_TLS_1_3),
        );
    }

    public static function supportedVersionsServer(): TlsExtension
    {
        return new TlsExtension(
            ExtensionType::SUPPORTED_VERSIONS,
            \pack('n', ExtensionType::VERSION_TLS_1_3),
        );
    }

    /**
     * @param list<int> $groups
     */
    public static function supportedGroups(array $groups = [ExtensionType::GROUP_X25519]): TlsExtension
    {
        $bytes = '';

        foreach ($groups as $group) {
            self::assertUint16($group, 'Supported group');
            $bytes .= \pack('n', $group);
        }

        return new TlsExtension(ExtensionType::SUPPORTED_GROUPS, \pack('n', \strlen($bytes)) . $bytes);
    }

    public static function keyShareClient(string $x25519PublicKey): TlsExtension
    {
        if (\strlen($x25519PublicKey) !== 32) {
            throw new InvalidArgumentException('X25519 public key must be 32 bytes');
        }

        $entry = \pack('n', ExtensionType::GROUP_X25519)
            . \pack('n', 32)
            . $x25519PublicKey;

        return new TlsExtension(
            ExtensionType::KEY_SHARE,
            \pack('n', \strlen($entry)) . $entry,
        );
    }

    public static function keyShareServer(string $x25519PublicKey): TlsExtension
    {
        if (\strlen($x25519PublicKey) !== 32) {
            throw new InvalidArgumentException('X25519 public key must be 32 bytes');
        }

        return new TlsExtension(
            ExtensionType::KEY_SHARE,
            \pack('n', ExtensionType::GROUP_X25519) . \pack('n', 32) . $x25519PublicKey,
        );
    }

    /**
     * @param list<int> $schemes
     */
    public static function signatureAlgorithms(array $schemes): TlsExtension
    {
        $bytes = '';

        foreach ($schemes as $scheme) {
            self::assertUint16($scheme, 'Signature scheme');
            $bytes .= \pack('n', $scheme);
        }

        return new TlsExtension(ExtensionType::SIGNATURE_ALGORITHMS, \pack('n', \strlen($bytes)) . $bytes);
    }

    /**
     * @param list<string> $protocols
     */
    public static function alpn(array $protocols): TlsExtension
    {
        if ($protocols === []) {
            throw new InvalidArgumentException('ALPN protocol list must not be empty');
        }

        $list = '';

        foreach ($protocols as $protocol) {
            $length = \strlen($protocol);

            if ($length < 1 || $length > 255) {
                throw new InvalidArgumentException('ALPN protocol length must be between 1 and 255 bytes');
            }

            $list .= \pack('C', $length) . $protocol;
        }

        if (\strlen($list) > 0xFFFF) {
            throw new InvalidArgumentException('ALPN protocol list exceeds 65535 bytes');
        }

        return new TlsExtension(ExtensionType::ALPN, \pack('n', \strlen($list)) . $list);
    }

    public static function serverName(string $hostname): TlsExtension
    {
        $hostname = \trim($hostname);

        if ($hostname === '' || \strlen($hostname) > 255 || \preg_match('/[\x00-\x20]/', $hostname) === 1) {
            throw new InvalidArgumentException('Invalid SNI hostname');
        }

        $entry = "\x00" . \pack('n', \strlen($hostname)) . $hostname;

        return new TlsExtension(ExtensionType::SERVER_NAME, \pack('n', \strlen($entry)) . $entry);
    }

    public static function parseServerName(string $data): ?string
    {
        $reader = new TlsReader($data);
        $names = new TlsReader($reader->readVector16());
        $reader->assertEnd();

        while ($names->remaining() > 0) {
            $type = $names->readUint8();
            $name = $names->readVector16();

            if ($type === 0) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param list<int> $modes
     */
    public static function pskKeyExchangeModes(array $modes = [1]): TlsExtension
    {
        $bytes = \pack('C', \count($modes));

        foreach ($modes as $mode) {
            $bytes .= \pack('C', $mode);
        }

        return new TlsExtension(ExtensionType::PSK_KEY_EXCHANGE_MODES, $bytes);
    }

    public static function earlyData(): TlsExtension
    {
        return new TlsExtension(ExtensionType::EARLY_DATA, '');
    }

    public static function quicTransportParameters(string $parameters): TlsExtension
    {
        return new TlsExtension(ExtensionType::QUIC_TRANSPORT_PARAMETERS, $parameters);
    }

    public static function parseClientX25519KeyShare(string $data): ?string
    {
        $reader = new TlsReader($data);
        $shares = new TlsReader($reader->readVector16());

        while ($shares->remaining() > 0) {
            $group = $shares->readUint16();
            $key = $shares->readVector16();

            if ($group === ExtensionType::GROUP_X25519) {
                if (\strlen($key) !== 32) {
                    throw new QuicException('Invalid X25519 key share length');
                }

                return $key;
            }
        }

        return null;
    }

    public static function parseServerX25519KeyShare(string $data): ?string
    {
        $reader = new TlsReader($data);
        $group = $reader->readUint16();
        $key = $reader->readVector16();
        $reader->assertEnd();

        if ($group !== ExtensionType::GROUP_X25519) {
            return null;
        }

        if (\strlen($key) !== 32) {
            throw new QuicException('Invalid X25519 key share length');
        }

        return $key;
    }

    /**
     * @return list<int>
     */
    public static function parseClientSupportedVersions(string $data): array
    {
        $reader = new TlsReader($data);
        $versions = new TlsReader($reader->readVector8());
        $result = [];

        while ($versions->remaining() > 0) {
            $result[] = $versions->readUint16();
        }

        return $result;
    }

    public static function parseServerSupportedVersion(string $data): int
    {
        $reader = new TlsReader($data);
        $version = $reader->readUint16();
        $reader->assertEnd();

        return $version;
    }

    /**
     * @return list<string>
     */
    public static function parseAlpn(string $data): array
    {
        $reader = new TlsReader($data);
        $protocols = new TlsReader($reader->readVector16());
        $result = [];

        while ($protocols->remaining() > 0) {
            $result[] = $protocols->readVector8();
        }

        return $result;
    }

    private static function assertUint16(int $value, string $label): void
    {
        if ($value < 0 || $value > 0xFFFF) {
            throw new InvalidArgumentException($label . ' must be an unsigned 16-bit integer');
        }
    }
}
