<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

/**
 * TLS 1.3 PreSharedKey client extension codec (RFC 8446 Section 4.2.11).
 */
final class PreSharedKey
{
    /**
     * @return array{
     *     identities: list<array{ticket: string, age: int}>,
     *     binders: list<string>,
     *     truncatedLength: int,
     *     bindersFieldLength: int
     * }
     */
    public static function parse(string $data): array
    {
        $total = \strlen($data);
        $offset = 0;

        if ($offset + 2 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $identitiesLength = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
        $offset += 2;

        if ($offset + $identitiesLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $identitiesEnd = $offset + $identitiesLength;
        $identities = [];

        while ($offset < $identitiesEnd) {
            if ($offset + 2 > $identitiesEnd) {
                throw new QuicException('Truncated TLS structure');
            }

            $ticketLength = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
            $offset += 2;

            if ($offset + $ticketLength > $identitiesEnd) {
                throw new QuicException('Truncated TLS structure');
            }

            $ticket = \substr($data, $offset, $ticketLength);
            $offset += $ticketLength;

            if ($offset + 4 > $identitiesEnd) {
                throw new QuicException('Truncated TLS structure');
            }

            /** @var array{1: int} $unpacked */
            $unpacked = \unpack('N', $data, $offset) ?: [1 => 0];
            $age = $unpacked[1];
            $offset += 4;
            $identities[] = ['ticket' => $ticket, 'age' => $age];
        }

        $truncatedLength = $offset;

        if ($offset + 2 > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $bindersLength = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
        $offset += 2;

        if ($offset + $bindersLength > $total) {
            throw new QuicException('Truncated TLS structure');
        }

        $bindersEnd = $offset + $bindersLength;
        $binders = [];

        while ($offset < $bindersEnd) {
            $binderLength = \ord($data[$offset++]);

            if ($offset + $binderLength > $bindersEnd) {
                throw new QuicException('Truncated TLS structure');
            }

            $binders[] = \substr($data, $offset, $binderLength);
            $offset += $binderLength;
        }

        if ($offset !== $total) {
            throw new QuicException('Trailing TLS structure bytes');
        }

        $bindersFieldLength = $total - $truncatedLength;

        if ($bindersFieldLength <= 0) {
            throw new QuicException('Invalid PreSharedKey binders field');
        }

        return [
            'identities' => $identities,
            'binders' => $binders,
            'truncatedLength' => $truncatedLength,
            'bindersFieldLength' => $bindersFieldLength,
        ];
    }

    public static function truncateClientHello(string $clientHelloBytes, string $pskExtensionData): string
    {
        $parsed = self::parse($pskExtensionData);
        $length = \strlen($clientHelloBytes) - $parsed['bindersFieldLength'];

        if ($length <= 0) {
            throw new QuicException('Invalid PreSharedKey binders length');
        }

        return \substr($clientHelloBytes, 0, $length);
    }

    public static function clientExtensionData(string $ticket, string $binder, int $age = 0): string
    {
        $identity = \pack('n', \strlen($ticket)) . $ticket . \pack('N', $age);
        $identities = \pack('n', \strlen($identity)) . $identity;
        $binders = \pack('n', 1 + \strlen($binder)) . \pack('C', \strlen($binder)) . $binder;

        return $identities . $binders;
    }

    public static function clientExtension(string $ticket, string $binder, int $age = 0): TlsExtension
    {
        return new TlsExtension(ExtensionType::PRE_SHARED_KEY, self::clientExtensionData($ticket, $binder, $age));
    }

    public static function serverSelection(int $identityIndex = 0): TlsExtension
    {
        return new TlsExtension(ExtensionType::PRE_SHARED_KEY, \pack('n', $identityIndex));
    }
}
