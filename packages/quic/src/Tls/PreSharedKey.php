<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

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
        $reader = new TlsReader($data);
        $identitiesBytes = $reader->readVector16();
        $identitiesReader = new TlsReader($identitiesBytes);
        $identities = [];

        while ($identitiesReader->remaining() > 0) {
            $ticket = $identitiesReader->readVector16();
            $age = $identitiesReader->readUint32();
            $identities[] = ['ticket' => $ticket, 'age' => $age];
        }

        $truncatedLength = $reader->offset();
        $bindersBytes = $reader->readVector16();
        $bindersReader = new TlsReader($bindersBytes);
        $binders = [];

        while ($bindersReader->remaining() > 0) {
            $binders[] = $bindersReader->readVector8();
        }

        $reader->assertEnd();
        $bindersFieldLength = \strlen($data) - $truncatedLength;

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
