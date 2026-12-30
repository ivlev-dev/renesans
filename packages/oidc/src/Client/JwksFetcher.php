<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Renesans\Http\Message\Request;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Key\JwkSet;
use Renesans\Jwt\Key\KeySet;
use Renesans\Oidc\Client\Internal\OidcHttpTransport;
use Renesans\Oidc\Exception\JwksException;
use Renesans\Oidc\Support\Url;

final class JwksFetcher implements JwksProviderInterface
{
    private readonly JwksCacheInterface $cache;

    private readonly ClientInterface $httpClient;

    /**
     * @var array<string, int>
     */
    private array $refreshCooldowns = [];

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        ClientInterface $httpClient,
        private readonly ?Closure $clock = null,
        private readonly int $ttlSeconds = 3600,
        ?JwksCacheInterface $cache = null,
        private readonly bool $allowInsecureHttp = false,
        bool $allowUnsafeRedirectingClient = false,
        private readonly int $refreshCooldownSeconds = 30,
    ) {
        if ($this->ttlSeconds < 1) {
            throw new \InvalidArgumentException('JWKS cache TTL must be positive');
        }

        if ($this->refreshCooldownSeconds < 0) {
            throw new \InvalidArgumentException('JWKS refresh cooldown must not be negative');
        }

        $this->cache = $cache ?? new InMemoryJwksCache($this->clock, $this->ttlSeconds);
        $this->httpClient = OidcHttpTransport::wrap(
            $httpClient,
            $this->allowInsecureHttp,
            $allowUnsafeRedirectingClient,
        );
    }

    public function getKeys(string $jwksUri, bool $forceRefresh = false): KeySet
    {
        $now = $this->now();

        if (!$forceRefresh) {
            $cached = $this->cache->get($jwksUri, $now);

            if ($cached !== null) {
                return $cached;
            }
        } elseif (!$this->reserveForcedRefresh($jwksUri, $now)) {
            $cached = $this->cache->get($jwksUri, $now);

            if ($cached !== null) {
                return $cached;
            }

            throw new JwksException('JWKS refresh is throttled; try again later');
        }

        $keys = $this->fetch($jwksUri);
        $this->cache->set($jwksUri, $keys, $now + $this->ttlSeconds);

        return $keys;
    }

    public function clearCache(?string $jwksUri = null): void
    {
        if ($jwksUri === null) {
            $this->cache->clear();
            $this->refreshCooldowns = [];

            return;
        }

        $this->cache->delete($jwksUri);
        unset($this->refreshCooldowns[$jwksUri]);
    }

    private function reserveForcedRefresh(string $jwksUri, int $now): bool
    {
        if ($this->refreshCooldownSeconds === 0) {
            return true;
        }

        if ($this->cache instanceof JwksRefreshThrottleInterface) {
            return $this->cache->reserveRefresh($jwksUri, $now, $this->refreshCooldownSeconds);
        }

        $blockedUntil = $this->refreshCooldowns[$jwksUri] ?? null;

        if ($blockedUntil !== null && $blockedUntil > $now) {
            return false;
        }

        $this->refreshCooldowns[$jwksUri] = $now + $this->refreshCooldownSeconds;

        return true;
    }

    private function fetch(string $jwksUri): KeySet
    {
        if (!Url::isHttpUrl($jwksUri, $this->allowInsecureHttp)) {
            throw new JwksException('JWKS URI is not allowed by the URL policy');
        }

        $request = new Request('GET', $jwksUri, [
            'Accept' => 'application/json',
        ]);

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new JwksException('JWKS request failed: ' . $exception->getMessage(), 0, $exception);
        }

        $status = $response->getStatusCode();

        if ($status >= 300 && $status < 400) {
            throw new JwksException('JWKS endpoint redirected with HTTP ' . $status . '; redirects are not allowed');
        }

        if ($status < 200 || $status >= 300) {
            throw new JwksException('JWKS request failed with HTTP ' . $status);
        }

        $body = (string) $response->getBody();

        if ($body === '' || strspn($body, " \t\n\r\0\x0B") === strlen($body)) {
            throw new JwksException('JWKS response is empty');
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JwksException('JWKS response is not valid JSON', 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new JwksException('JWKS response must be a JSON object');
        }

        if (!array_key_exists('keys', $decoded) || !is_array($decoded['keys']) || $decoded['keys'] === []) {
            throw new JwksException('JWKS response must contain a non-empty "keys" array');
        }

        try {
            $keys = JwkSet::fromArray($decoded)->toKeySet();
        } catch (JwtException $exception) {
            throw new JwksException('JWKS response is invalid: ' . $exception->getMessage(), 0, $exception);
        }

        if ($keys->count() === 0) {
            throw new JwksException('JWKS response contains no usable signing keys');
        }

        return $keys;
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
