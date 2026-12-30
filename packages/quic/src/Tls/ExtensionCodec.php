<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final class ExtensionCodec
{
    /**
     * @param list<TlsExtension> $extensions
     */
    public static function encodeAll(array $extensions): string
    {
        $bytes = '';

        foreach ($extensions as $extension) {
            $bytes .= \pack('nn', $extension->type, \strlen($extension->data)) . $extension->data;
        }

        return $bytes;
    }

    /**
     * @return list<TlsExtension>
     */
    public static function decodeAll(string $data): array
    {
        $extensions = [];
        $seen = [];
        $total = \strlen($data);
        $offset = 0;

        while ($offset < $total) {
            if ($offset + 4 > $total) {
                throw new QuicException('Truncated TLS structure');
            }

            $type = (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
            $length = (\ord($data[$offset + 2]) << 8) | \ord($data[$offset + 3]);
            $offset += 4;

            if ($offset + $length > $total) {
                throw new QuicException('Truncated TLS structure');
            }

            if (isset($seen[$type])) {
                throw new QuicException('Duplicate TLS extension type: ' . $type);
            }

            $seen[$type] = true;
            $extensions[] = new TlsExtension($type, \substr($data, $offset, $length));
            $offset += $length;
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
