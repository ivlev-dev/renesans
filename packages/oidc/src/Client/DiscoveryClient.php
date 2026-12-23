<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Renesans\Http\Message\Request;
use Renesans\Oidc\Client\Internal\OidcHttpTransport;
use Renesans\Oidc\Exception\DiscoveryException;
use Renesans\Oidc\Support\Url;
use Throwable;

class DiscoveryClient
{
    private readonly ?Closure $clock;

    /**
     * @var array<string, string>
     */
    private array $normalizedIssuers = [];

    /**
     * @var list<string>|null
     */
    private ?array $normalizedAllowedEndpointHosts = null;

    private readonly ClientInterface $httpClient;

    /**
     * @param array<array-key, mixed> $allowedEndpointHosts
     */
    public function __construct(
        ClientInterface $httpClient,
        private readonly ?DiscoveryCacheInterface $cache = null,
        ?Closure $clock = null,
        private readonly ?ProviderMetadata $metadata = null,
        private readonly array $allowedEndpointHosts = [],
        private readonly bool $allowInsecureHttp = false,
        bool $allowUnsafeRedirectingClient = false,
    ) {
        $this->clock = $clock;
        $this->httpClient = OidcHttpTransport::wrap(
            $httpClient,
            $this->allowInsecureHttp,
            $allowUnsafeRedirectingClient,
        );
    }

    public function discover(string $issuer, int $ttlSeconds = 3600, bool $refresh = false): ProviderMetadata
    {
        if ($ttlSeconds < 1) {
            throw new DiscoveryException('Discovery TTL must be positive');
        }

        try {
            $normalizedIssuer = $this->normalizedIssuers[$issuer]
                ??= Url::normalizeIssuer($issuer, $this->allowInsecureHttp);
            $this->normalizedAllowedEndpointHosts ??= Url::normalizeEndpointHosts($this->allowedEndpointHosts);
        } catch (\InvalidArgumentException $exception) {
            throw new DiscoveryException($exception->getMessage(), 0, $exception);
        }

        if ($this->metadata !== null) {
            $validated = $this->validateMetadata($this->metadata, $normalizedIssuer);

            if ($validated === null) {
                throw new DiscoveryException('Injected metadata issuer does not match the expected issuer');
            }

            return $validated;
        }

        if (!$refresh && $this->cache !== null) {
            $cached = $this->cache instanceof PolicyAwareDiscoveryCacheInterface
                ? $this->cache->getForPolicy(
                    $normalizedIssuer,
                    $this->allowedEndpointHosts,
                    $this->allowInsecureHttp,
                    $this->now(),
                )
                : $this->cache->get($normalizedIssuer, $this->now());

            if ($cached !== null) {
                $validated = $this->validateMetadata($cached, $normalizedIssuer);

                if ($validated !== null) {
                    return $validated;
                }

                $this->cache->delete($normalizedIssuer);
            }
        }

        $url = $normalizedIssuer . '/.well-known/openid-configuration';
        $request = new Request('GET', $url, [
            'Accept' => 'application/json',
        ]);

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new DiscoveryException('Discovery request failed: ' . $exception->getMessage(), 0, $exception);
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status >= 300 && $status < 400) {
            throw new DiscoveryException('Discovery endpoint redirected with HTTP ' . $status . '; redirects are not allowed');
        }

        if ($status < 200 || $status >= 300) {
            throw new DiscoveryException('Discovery request failed with HTTP ' . $status);
        }

        $decoded = $this->decodeObject($body);

        if ($decoded === null) {
            throw new DiscoveryException('Discovery response is not a valid JSON object');
        }

        $metadata = ProviderMetadata::fromArray(
            $decoded,
            $normalizedIssuer,
            $this->allowedEndpointHosts,
            $this->allowInsecureHttp,
        );

        if ($this->cache !== null) {
            $this->cache->set($normalizedIssuer, $metadata, $this->now() + $ttlSeconds);
        }

        return $metadata;
    }

    /**
     * Re-validates cached/injected metadata against the requested issuer and
     * the current client options (allowedEndpointHosts / allowInsecureHttp).
     * Returns null when the stored metadata does not satisfy the policy.
     */
    private function validateMetadata(ProviderMetadata $metadata, string $expectedIssuer): ?ProviderMetadata
    {
        $allowedHosts = $this->normalizedAllowedEndpointHosts ?? $this->allowedEndpointHosts;

        if (
            $metadata->allowInsecureHttp === $this->allowInsecureHttp
            && $metadata->allowedEndpointHosts === $allowedHosts
            && rtrim($metadata->issuer, '/') === rtrim($expectedIssuer, '/')
        ) {
            return $metadata;
        }

        try {
            $validated = ProviderMetadata::fromArray(
                $metadata->toArray(),
                $expectedIssuer,
                $allowedHosts,
                $this->allowInsecureHttp,
            );
        } catch (Throwable) {
            return null;
        }

        if (
            $validated->issuer !== $metadata->issuer
            || $validated->allowInsecureHttp !== $metadata->allowInsecureHttp
            || $validated->allowedEndpointHosts !== $metadata->allowedEndpointHosts
        ) {
            return $validated;
        }

        return $metadata;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeObject(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            return null;
        }

        foreach ($decoded as $key => $_) {
            if (!is_string($key)) {
                return null;
            }
        }

        return $decoded;
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
