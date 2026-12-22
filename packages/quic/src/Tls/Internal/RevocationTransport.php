<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

/**
 * Transport abstraction that supports both GET URL fetches and OCSP POST requests.
 */
interface RevocationTransport
{
    public function fetch(string $url): ?string;

    public function fetchOcsp(string $url, string $requestDer): ?string;
}
