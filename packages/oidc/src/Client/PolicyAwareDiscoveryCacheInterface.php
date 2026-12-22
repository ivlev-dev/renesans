<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

/**
 * Optional policy-aware extension of DiscoveryCacheInterface.
 *
 * Cached metadata is revalidated against the caller's current endpoint policy
 * (allowedEndpointHosts / allowInsecureHttp) instead of trusting policy fields
 * stored in the cache entry. DiscoveryClient uses this interface when the
 * cache implements it, so a poisoned cache record with an expanded allowlist
 * cannot bypass the current client options.
 */
interface PolicyAwareDiscoveryCacheInterface extends DiscoveryCacheInterface
{
    /**
     * @param array<array-key, mixed> $allowedEndpointHosts
     */
    public function getForPolicy(
        string $issuer,
        array $allowedEndpointHosts,
        bool $allowInsecureHttp,
        ?int $now = null,
    ): ?ProviderMetadata;
}
