<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;

final class Tls13Extensions
{
    public static function supportedVersionsClient(): TlsExtension
    {
        /** @var TlsExtension|null $extension */
        static $extension = null;

        return $extension ??= new TlsExtension(
            ExtensionType::SUPPORTED_VERSIONS,
            "\x02" . \pack('n', ExtensionType::VERSION_TLS_1_3),
        );
    }

    public static function supportedVersionsServer(): TlsExtension
    {
        /** @var TlsExtension|null $extension */
        static $extension = null;

        return $extension ??= new TlsExtension(
            ExtensionType::SUPPORTED_VERSIONS,
            \pack('n', ExtensionType::VERSION_TLS_1_3),
        );
    }

    /**
     * @param list<int> $groups
     */
    public static function supportedGroups(array $groups = [ExtensionType::GROUP_X25519]): TlsExtension
    {
        if ($groups === [ExtensionType::GROUP_X25519]) {
            /** @var TlsExtension|null $extension */
            static $extension = null;

            return $extension ??= new TlsExtension(ExtensionType::SUPPORTED_GROUPS, "\x00\x02\x00\x1d");
        }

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

        return new TlsExtension(
            ExtensionType::KEY_SHARE,
            "\x00\x24" . \pack('nn', ExtensionType::GROUP_X25519, 32) . $x25519PublicKey,
        );
    }

    public static function keyShareServer(string $x25519PublicKey): TlsExtension
    {
        if (\strlen($x25519PublicKey) !== 32) {
            throw new InvalidArgumentException('X25519 public key must be 32 bytes');
        }

        return new TlsExtension(
            ExtensionType::KEY_SHARE,
            \pack('nn', ExtensionType::GROUP_X25519, 32) . $x25519PublicKey,
        );
    }

    /**
     * @param list<int> $schemes
     */
    public static function signatureAlgorithms(array $schemes): TlsExtension
    {
        static $cache = [];

        $key = \count($schemes) <= 16 ? \implode(',', $schemes) : null;

        if ($key !== null && isset($cache[$key])) {
            return $cache[$key];
        }

        $bytes = '';

        foreach ($schemes as $scheme) {
            self::assertUint16($scheme, 'Signature scheme');
            $bytes .= \pack('n', $scheme);
        }

        $extension = new TlsExtension(
            ExtensionType::SIGNATURE_ALGORITHMS,
            \pack('n', \strlen($bytes)) . $bytes,
        );

        if ($key !== null) {
            if (\count($cache) >= 32) {
                $cache = [];
            }
            $cache[$key] = $extension;
        }

        return $extension;
    }

    /**
     * @param list<string> $protocols
     */
    public static function alpn(array $protocols): TlsExtension
    {
        if ($protocols === []) {
            throw new InvalidArgumentException('ALPN protocol list must not be empty');
        }

        if ($protocols === ['h3']) {
            /** @var TlsExtension|null $extension */
            static $extension = null;

            return $extension ??= new TlsExtension(ExtensionType::ALPN, "\x00\x03\x02h3");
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

        $offset = 2;
        $end = $offset + $listLength;

        while ($offset < $end) {
            $type = \ord($data[$offset++]);

            if ($offset + 2 > $end) {
                throw new QuicException('Truncated TLS structure');
            }

            $nameLength = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
            $offset += 2;

            if ($offset + $nameLength > $end) {
                throw new QuicException('Truncated TLS structure');
            }

            $name = \substr($data, $offset, $nameLength);
            $offset += $nameLength;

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
        if ($modes === [1]) {
            /** @var TlsExtension|null $extension */
            static $extension = null;

            return $extension ??= new TlsExtension(ExtensionType::PSK_KEY_EXCHANGE_MODES, "\x01\x01");
        }

        $bytes = \pack('C', \count($modes));

        foreach ($modes as $mode) {
            $bytes .= \pack('C', $mode);
        }

        return new TlsExtension(ExtensionType::PSK_KEY_EXCHANGE_MODES, $bytes);
    }

    public static function earlyData(): TlsExtension
    {
        /** @var TlsExtension|null $extension */
        static $extension = null;

        return $extension ??= new TlsExtension(ExtensionType::EARLY_DATA, '');
    }

    public static function quicTransportParameters(string $parameters): TlsExtension
    {
        return new TlsExtension(ExtensionType::QUIC_TRANSPORT_PARAMETERS, $parameters);
    }

    public static function parseClientX25519KeyShare(string $data): ?string
    {
        $total = \strlen($data);

        if ($total < 2) {
            throw new QuicException('Truncated TLS structure');
        }

        $listLength = (\ord($data[0]) << 8) | \ord($data[1]);

        if (2 + $listLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $offset = 2;
        $end = $offset + $listLength;

        while ($offset < $end) {
            if ($offset + 2 > $end) {
                throw new QuicException('Truncated TLS structure');
            }

            $group = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
            $offset += 2;

            if ($offset + 2 > $end) {
                throw new QuicException('Truncated TLS structure');
            }

            $keyLength = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
            $offset += 2;

            if ($offset + $keyLength > $end) {
                throw new QuicException('Truncated TLS structure');
            }

            $key = \substr($data, $offset, $keyLength);
            $offset += $keyLength;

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
        $total = \strlen($data);

        if ($total < 4) {
            throw new QuicException('Truncated TLS structure');
        }

        $group = (\ord($data[0]) << 8) | \ord($data[1]);
        $keyLength = (\ord($data[2]) << 8) | \ord($data[3]);

        if (4 + $keyLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        if (4 + $keyLength !== $total) {
            throw new QuicException('Trailing TLS structure bytes');
        }

        if ($group !== ExtensionType::GROUP_X25519) {
            return null;
        }

        if ($keyLength !== 32) {
            throw new QuicException('Invalid X25519 key share length');
        }

        return \substr($data, 4, $keyLength);
    }

    /**
     * @return list<int>
     */
    public static function parseClientSupportedVersions(string $data): array
    {
        $total = \strlen($data);

        if ($total < 1) {
            throw new QuicException('Truncated TLS structure');
        }

        $listLength = \ord($data[0]);

        if (1 + $listLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $end = 1 + $listLength;
        $offset = 1;
        $result = [];

        while ($offset < $end) {
            if ($offset + 2 > $end) {
                throw new QuicException('Truncated TLS structure');
            }

            $result[] = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
            $offset += 2;
        }

        return $result;
    }

    /**
     * @return list<int>
     */
    public static function parsePskKeyExchangeModes(string $data): array
    {
        $total = \strlen($data);

        if ($total < 1) {
            throw new QuicException('Truncated TLS structure');
        }

        $length = \ord($data[0]);

        if (1 + $length !== $total || $length === 0) {
            throw new QuicException('Invalid psk_key_exchange_modes extension');
        }

        $modes = [];

        for ($offset = 1; $offset <= $length; $offset++) {
            $modes[] = \ord($data[$offset]);
        }

        return $modes;
    }

    public static function parseServerSupportedVersion(string $data): int
    {
        $total = \strlen($data);

        if ($total < 2) {
            throw new QuicException('Truncated TLS structure');
        }

        if ($total !== 2) {
            throw new QuicException('Trailing TLS structure bytes');
        }

        return (\ord($data[0]) << 8) | \ord($data[1]);
    }

    /**
     * @return list<string>
     */
    public static function parseAlpn(string $data): array
    {
        $total = \strlen($data);

        if ($total < 2) {
            throw new QuicException('Truncated TLS structure');
        }

        $listLength = (\ord($data[0]) << 8) | \ord($data[1]);

        if (2 + $listLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $end = 2 + $listLength;
        $offset = 2;
        $result = [];

        while ($offset < $end) {
            $length = \ord($data[$offset++]);

            if ($offset + $length > $end) {
                throw new QuicException('Truncated TLS structure');
            }

            $result[] = \substr($data, $offset, $length);
            $offset += $length;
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
