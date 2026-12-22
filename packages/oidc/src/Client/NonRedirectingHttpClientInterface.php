<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

/**
 * Marker for PSR-18 clients that never follow redirects internally.
 *
 * Implementations must return 3xx responses to the caller unchanged and must
 * not re-send the request (including Authorization headers, client secrets or
 * authorization codes) to a Location target. OIDC rejects every 3xx response
 * from discovery, token, JWKS and UserInfo endpoints.
 */
interface NonRedirectingHttpClientInterface
{
}
