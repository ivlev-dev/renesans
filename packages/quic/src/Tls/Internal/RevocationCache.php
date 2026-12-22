<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

/**
 * Persistent cache abstraction for fetched CRL, OCSP and AIA data.
 */
interface RevocationCache
{
    public function get(string $key): ?string;

    public function put(string $key, string $value, int $ttl): void;
}
