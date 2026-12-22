<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client\Internal;

use Closure;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Client\HttpClient;
use Renesans\Oidc\Client\AddressFilteringHttpClientInterface;
use Renesans\Oidc\Client\NonRedirectingHttpClientInterface;
use Renesans\Oidc\Support\EndpointAddressPolicy;
use Throwable;

/**
 * Enforces OIDC HTTP transport guarantees: no automatic redirects and
 * connection-time validation/pinning of resolved endpoint addresses.
 *
 * For Renesans\Http\Client\HttpClient an owned client copy is created with
 * redirects disabled and an addressFilter that only allows global unicast
 * addresses (or loopback when allowInsecureHttp is explicitly enabled).
 * Other PSR-18 clients must implement both NonRedirectingHttpClientInterface
 * and AddressFilteringHttpClientInterface (the endpoint address filter is
 * injected through withAddressFilter()), or explicitly opt in with
 * allowUnsafeRedirectingClient: true (development only); callers still reject
 * any 3xx response.
 *
 * Re-wrapping an already wrapped transport never widens its policy:
 * allowInsecureHttp can only become stricter (true -> false), in which case a
 * new transport with the stricter address policy is created.
 *
 * @internal
 */
final class OidcHttpTransport implements ClientInterface, NonRedirectingHttpClientInterface
{
    /**
     * @param (Closure(string): bool)|null $addressFilter
     */
    private function __construct(
        private readonly ClientInterface $client,
        private readonly ?HttpClient $ownedClient = null,
        private readonly bool $allowInsecureHttp = false,
        private readonly ?AddressFilteringHttpClientInterface $filteringClient = null,
        private readonly ?Closure $addressFilter = null,
    ) {
    }

    public static function wrap(
        ClientInterface $client,
        bool $allowInsecureHttp = false,
        bool $allowUnsafeRedirectingClient = false,
    ): ClientInterface {
        if ($client instanceof self) {
            if (!$client->allowInsecureHttp || $allowInsecureHttp) {
                return $client;
            }

            if ($client->ownedClient !== null) {
                return self::wrap($client->ownedClient, false);
            }

            if ($client->filteringClient !== null && $client->addressFilter !== null) {
                $previousFilter = $client->addressFilter;
                $strictFilter = static fn (string $ip): bool => $previousFilter($ip)
                    && EndpointAddressPolicy::isAllowedAddress($ip, false);
                $filtered = $client->filteringClient->withAddressFilter($strictFilter);

                if (!$filtered instanceof NonRedirectingHttpClientInterface) {
                    throw new InvalidArgumentException(sprintf(
                        'OIDC HTTP client %s returned a redirecting client from withAddressFilter(); '
                        . 'the filtered client must implement %s.',
                        get_debug_type($client->filteringClient),
                        NonRedirectingHttpClientInterface::class,
                    ));
                }

                return new self($filtered, null, false, $client->filteringClient, $strictFilter);
            }

            throw new InvalidArgumentException(
                'OIDC HTTP transport cannot be re-wrapped with a stricter address policy.',
            );
        }

        if ($client instanceof HttpClient) {
            $options = $client->getOptions();
            $existingFilter = $options->addressFilter;
            $addressFilter = static function (string $ip) use ($existingFilter, $allowInsecureHttp): bool {
                if ($existingFilter !== null && !$existingFilter($ip)) {
                    return false;
                }

                return EndpointAddressPolicy::isAllowedAddress($ip, $allowInsecureHttp);
            };
            $owned = $client->withOptions(
                $options->withRedirectsDisabled()->withAddressFilter($addressFilter),
            );

            return new self($owned, $owned, $allowInsecureHttp);
        }

        if (
            $client instanceof NonRedirectingHttpClientInterface
            && $client instanceof AddressFilteringHttpClientInterface
        ) {
            $addressFilter = static fn (string $ip): bool => EndpointAddressPolicy::isAllowedAddress(
                $ip,
                $allowInsecureHttp,
            );
            $filtered = $client->withAddressFilter($addressFilter);

            if (!$filtered instanceof NonRedirectingHttpClientInterface) {
                throw new InvalidArgumentException(sprintf(
                    'OIDC HTTP client %s returned a redirecting client from withAddressFilter(); '
                    . 'the filtered client must implement %s.',
                    get_debug_type($client),
                    NonRedirectingHttpClientInterface::class,
                ));
            }

            return new self($filtered, null, $allowInsecureHttp, $client, $addressFilter);
        }

        if ($allowUnsafeRedirectingClient) {
            return $client;
        }

        throw new InvalidArgumentException(sprintf(
            'OIDC HTTP client %s does not guarantee non-redirecting and address-filtering behavior; '
            . 'use Renesans\\Http\\Client\\HttpClient, implement %s and %s, '
            . 'or explicitly opt in with allowUnsafeRedirectingClient: true (unsafe, development only).',
            get_debug_type($client),
            NonRedirectingHttpClientInterface::class,
            AddressFilteringHttpClientInterface::class,
        ));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->client->sendRequest($request);
    }

    public function getEffectiveClient(): ClientInterface
    {
        return $this->client;
    }

    public function __destruct()
    {
        if ($this->ownedClient === null) {
            return;
        }

        try {
            $this->ownedClient->close();
        } catch (Throwable) {
            // Destructor: closing the owned HTTP client is best-effort during shutdown.
        }
    }
}
