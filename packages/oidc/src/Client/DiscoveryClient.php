<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Renesans\Http\Message\Request;
use Renesans\Oidc\Exception\DiscoveryException;
use Renesans\Oidc\Support\Url;

class DiscoveryClient
{
    private readonly ?Closure $clock;

    /**
     * @var array<string, string>
     */
    private array $normalizedIssuers = [];

    /**
     * @param array<array-key, mixed> $allowedEndpointHosts
     */
    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly ?DiscoveryCacheInterface $cache = null,
        ?Closure $clock = null,
        private readonly ?ProviderMetadata $metadata = null,
        private readonly array $allowedEndpointHosts = [],
        private readonly bool $allowInsecureHttp = false,
    ) {
        $this->clock = $clock;
    }

    public function discover(string $issuer, int $ttlSeconds = 3600, bool $refresh = false): ProviderMetadata
    {
        if ($ttlSeconds < 1) {
            throw new DiscoveryException('Discovery TTL must be positive');
        }

        try {
            $normalizedIssuer = $this->normalizedIssuers[$issuer]
                ??= Url::normalizeIssuer($issuer, $this->allowInsecureHttp);
            Url::normalizeEndpointHosts($this->allowedEndpointHosts);
        } catch (\InvalidArgumentException $exception) {
            throw new DiscoveryException($exception->getMessage(), 0, $exception);
        }

        if ($this->metadata !== null) {
            if (rtrim($this->metadata->issuer, '/') !== rtrim($normalizedIssuer, '/')) {
                throw new DiscoveryException('Injected metadata issuer does not match the expected issuer');
            }

            return $this->metadata;
        }

        if (!$refresh && $this->cache !== null) {
            $cached = $this->cache->get($normalizedIssuer, $this->now());

            if ($cached !== null) {
                return $cached;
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
