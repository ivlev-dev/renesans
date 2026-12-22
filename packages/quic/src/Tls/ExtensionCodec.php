<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

final class ExtensionCodec
{
    /**
     * @param list<TlsExtension> $extensions
     */
    public static function encodeAll(array $extensions): string
    {
        $bytes = '';

        foreach ($extensions as $extension) {
            $bytes .= \pack('n', $extension->type)
                . \pack('n', \strlen($extension->data))
                . $extension->data;
        }

        return $bytes;
    }

    /**
     * @return list<TlsExtension>
     */
    public static function decodeAll(string $data): array
    {
        $reader = new TlsReader($data);
        $extensions = [];

        while ($reader->remaining() > 0) {
            $type = $reader->readUint16();
            $length = $reader->readUint16();

            if ($length > 65535) {
                throw new QuicException('Invalid TLS extension length');
            }

            $extensions[] = new TlsExtension($type, $reader->read($length));
        }

        return $extensions;
    }

    /**
     * @param list<TlsExtension> $extensions
     */
    public static function find(array $extensions, int $type): ?string
    {
        foreach ($extensions as $extension) {
            if ($extension->type === $type) {
                return $extension->data;
            }
        }

        return null;
    }
}
