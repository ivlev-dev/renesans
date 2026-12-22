<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use Psr\Http\Client\ClientInterface;

/**
 * Contract for PSR-18 clients that can enforce connection-time IP address
 * filtering (DNS rebinding / SSRF protection) for OIDC endpoints.
 *
 * Implementations must return a client (possibly a new instance) that refuses
 * to connect to any resolved IP address for which the supplied filter returns
 * false, while preserving non-redirecting behavior. OIDC requires this
 * interface together with NonRedirectingHttpClientInterface; marker-only
 * clients are rejected unless allowUnsafeRedirectingClient is explicitly set.
 */
interface AddressFilteringHttpClientInterface
{
    /**
     * @param Closure(string): bool $addressFilter
     */
    public function withAddressFilter(Closure $addressFilter): ClientInterface;
}
