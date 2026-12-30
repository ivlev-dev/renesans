<?php

declare(strict_types=1);

namespace Renesans\Http\Cache;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Throwable;

final class ResponseCacheMiddleware implements MiddlewareInterface
{
    private readonly ResponseCacheOptions $options;

    private readonly ResponseCacheStoreInterface $store;

    private int $hits = 0;

    private int $misses = 0;

    private int $bypasses = 0;

    private int $stores = 0;

    public function __construct(
        ?ResponseCacheOptions $options = null,
        ?ResponseCacheStoreInterface $store = null,
    ) {
        $this->options = $options ?? new ResponseCacheOptions();
        $this->store = $store ?? new MemoryResponseCacheStore();
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = \strtoupper($request->getMethod());

        if (!\in_array($method, $this->options->cacheableMethods, true)) {
            $this->bypasses++;

            return $this->mark($handler->handle($request), 'BYPASS');
        }

        if ($this->options->bypassWithAuthorization && $this->hasNonEmptyHeader($request, 'authorization')) {
            $this->bypasses++;

            return $this->mark($handler->handle($request), 'BYPASS');
        }

        if ($this->options->bypassWithCookie && $this->requestHasCookie($request)) {
            $this->bypasses++;

            return $this->mark($handler->handle($request), 'BYPASS');
        }

        if ($this->options->respectCacheControl && $this->requestBypassesCache($request)) {
            $this->bypasses++;

            return $this->mark($handler->handle($request), 'BYPASS');
        }

        $base = $this->buildBase($request, $method);
        $entry = $this->store->get(
            $base['key'],
            fn (string $name): string => $this->requestHeaderValue($request, $name),
        );

        if ($entry !== null) {
            $this->hits++;

            return $this->buildResponse($entry, 'HIT');
        }

        $this->misses++;
        $response = $this->storeResponse($handler->handle($request), $request, $base);

        return $this->mark($response, 'MISS');
    }

    public function clear(): void
    {
        $this->store->clear();
    }

    public function invalidate(
        string $uri,
        ?string $method = null,
        ?string $host = null,
        ?string $scheme = null,
    ): int {
        $targetPath = $uri;
        $targetQuery = null;

        if (\str_contains($uri, '://')) {
            $parts = \parse_url($uri);

            if (\is_array($parts)) {
                $targetPath = $parts['path'] ?? '/';
                $targetQuery = $parts['query'] ?? null;

                if ($host === null && isset($parts['host'])) {
                    $host = $parts['host'];

                    if (isset($parts['port'])) {
                        $host .= ':' . $parts['port'];
                    }
                }

                if ($scheme === null && isset($parts['scheme'])) {
                    $scheme = $parts['scheme'];
                }
            }
        } else {
            $queryPosition = \strpos($uri, '?');

            if ($queryPosition !== false) {
                $targetQuery = \substr($uri, $queryPosition + 1);
                $targetPath = \substr($uri, 0, $queryPosition);
            }
        }

        if ($targetPath === '') {
            $targetPath = '/';
        }

        if (!\str_starts_with($targetPath, '/')) {
            $targetPath = '/' . $targetPath;
        }

        $normalizedMethod = $method !== null ? \strtoupper(\trim($method)) : null;
        $normalizedHost = $host !== null ? \strtolower(\trim($host)) : null;
        $normalizedScheme = $scheme !== null ? \strtolower(\trim($scheme)) : null;

        return $this->store->removeWhere(
            static function (CacheEntry $entry) use ($targetPath, $targetQuery, $normalizedMethod, $normalizedHost, $normalizedScheme): bool {
                if ($targetQuery !== null) {
                    if ($entry->target !== $targetPath . '?' . $targetQuery) {
                        return false;
                    }
                } elseif ($entry->path !== $targetPath) {
                    return false;
                }

                if ($normalizedMethod !== null && $entry->method !== $normalizedMethod) {
                    return false;
                }

                if ($normalizedHost !== null) {
                    $entryHost = $entry->authority;
                    $colon = \strrpos($entryHost, ':');

                    if ($colon !== false) {
                        $entryHost = \substr($entryHost, 0, $colon);
                    }

                    if ($entry->authority !== $normalizedHost && $entryHost !== $normalizedHost) {
                        return false;
                    }
                }

                if ($normalizedScheme !== null && $entry->scheme !== $normalizedScheme) {
                    return false;
                }

                return true;
            },
        );
    }

    /**
     * @return array<string, int>
     */
    public function getStats(): array
    {
        return [
            'hits' => $this->hits,
            'misses' => $this->misses,
            'bypasses' => $this->bypasses,
            'stores' => $this->stores,
            'evictions' => $this->store->getEvictionCount(),
            'expired' => $this->store->getExpiredCount(),
            'entries' => $this->store->count(),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        return $this->getStats();
    }

    public function getEntryCount(): int
    {
        return $this->store->count();
    }

    /**
     * @return list<string>
     */
    private function headerValues(ServerRequestInterface $request, string $name): array
    {
        if ($request instanceof ServerRequest) {
            $headerMap = $request->getHeaderMap();

            return $headerMap[$name]['values'] ?? [];
        }

        /** @var list<string> $values */
        $values = $request->getHeader($name);

        return $values;
    }

    private function hasNonEmptyHeader(ServerRequestInterface $request, string $name): bool
    {
        foreach ($this->headerValues($request, $name) as $value) {
            if (\trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    private function requestHasCookie(ServerRequestInterface $request): bool
    {
        return $this->hasNonEmptyHeader($request, 'cookie') || $request->getCookieParams() !== [];
    }

    private function requestBypassesCache(ServerRequestInterface $request): bool
    {
        $lines = $this->headerValues($request, 'cache-control');

        if ($lines === []) {
            return false;
        }

        foreach ($lines as $line) {
            foreach (\explode(',', $line) as $directive) {
                $equals = \strpos($directive, '=');
                $name = \strtolower(\trim($equals === false ? $directive : \substr($directive, 0, $equals)));

                if ($name === 'no-store' || $name === 'no-cache') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{key: string, method: string, scheme: string, authority: string, path: string, target: string}
     */
    private function buildBase(ServerRequestInterface $request, string $method): array
    {
        $uri = $request->getUri();
        $scheme = \strtolower($uri->getScheme());
        $hostAuthority = \strtolower(\trim($request->getHeaderLine('Host')));
        $authority = $hostAuthority !== '' ? $hostAuthority : \strtolower($uri->getAuthority());

        if ($scheme === '') {
            $scheme = 'http';
        }

        if ($authority === '') {
            $authority = \strtolower($uri->getAuthority());
        }

        $path = $uri->getPath();

        if ($path === '') {
            $path = '/';
        }

        $query = $uri->getQuery();
        $target = $query !== '' ? $path . '?' . $query : $path;
        $key = $method . ' ' . $scheme . '://' . $authority . $target;

        return [
            'key' => $key,
            'method' => $method,
            'scheme' => $scheme,
            'authority' => $authority,
            'path' => $path,
            'target' => $target,
        ];
    }

    /**
     * @param array{key: string, method: string, scheme: string, authority: string, path: string, target: string} $base
     */
    private function storeResponse(
        ResponseInterface $response,
        ServerRequestInterface $request,
        array $base,
    ): ResponseInterface {
        if (!\in_array($response->getStatusCode(), $this->options->cacheableStatuses, true)) {
            return $response;
        }

        $varyNames = $this->extractVaryNames($response);

        if ($varyNames === null) {
            return $response;
        }

        if ($this->hasUnsafeResponseHeaders($response)) {
            return $response;
        }

        $ttl = $this->resolveTtl($response);

        if ($ttl === null || $ttl <= 0.0) {
            return $response;
        }

        $body = $response->getBody();
        $size = $body->getSize();

        if ($size === null || $size > $this->options->maxBodyBytes) {
            return $response;
        }

        $seekable = $body->isSeekable();

        if ($seekable) {
            try {
                $body->rewind();
            } catch (Throwable) {
                return $response;
            }
        }

        $contents = self::readLimited($body, $this->options->maxBodyBytes + 1);

        if (\strlen($contents) > $this->options->maxBodyBytes || \strlen($contents) !== $size) {
            if ($seekable) {
                try {
                    $body->rewind();
                } catch (Throwable $error) {
                    \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
                }

                return $response;
            }

            $remaining = '';

            try {
                $remaining = $body->getContents();
            } catch (Throwable $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }

            return $response->withBody(new Stream($contents . $remaining));
        }

        $headers = [];

        if ($response instanceof Response) {
            foreach ($response->getHeaderMap() as $header) {
                $headers[$header['name']] = $header['values'];
            }
        } else {
            $normalized = new Response(200, $response->getHeaders());

            foreach ($normalized->getHeaderMap() as $header) {
                $headers[$header['name']] = $header['values'];
            }
        }

        if (\array_key_exists($this->options->xCacheHeaderName, $headers)) {
            unset($headers[$this->options->xCacheHeaderName]);
        }

        $varyValues = [];

        foreach ($varyNames as $name) {
            $varyValues[$name] = $this->requestHeaderValue($request, $name);
        }

        $now = \microtime(true);
        $entry = new CacheEntry(
            $base['key'],
            $base['method'],
            $base['scheme'],
            $base['authority'],
            $base['path'],
            $base['target'],
            $varyNames,
            $varyValues,
            $response->getStatusCode(),
            $response->getReasonPhrase(),
            $response->getProtocolVersion(),
            $headers,
            $contents,
            $now,
            $now + $ttl,
        );

        if ($this->store->put($entry, $this->options->maxEntries)) {
            $this->stores++;
        }

        return $response->withBody(new Stream($contents));
    }

    private function hasUnsafeResponseHeaders(ResponseInterface $response): bool
    {
        if ($response instanceof Response) {
            $headerMap = $response->getHeaderMap();

            return isset($headerMap['set-cookie'])
                || isset($headerMap['www-authenticate'])
                || isset($headerMap['authorization']);
        }

        return $response->hasHeader('Set-Cookie')
            || $response->hasHeader('WWW-Authenticate')
            || $response->hasHeader('Authorization');
    }

    private function resolveTtl(ResponseInterface $response): ?float
    {
        $ttl = (float) $this->options->ttl;
        $directives = [];

        foreach ($response->getHeader('Cache-Control') as $line) {
            foreach (\explode(',', $line) as $part) {
                $part = \trim($part);

                if ($part === '') {
                    continue;
                }

                $pair = \explode('=', $part, 2);
                $name = \strtolower(\trim($pair[0]));
                $value = isset($pair[1]) ? \trim($pair[1], " \t\"'") : null;
                $directives[$name] = $value;
            }
        }

        if ($this->options->respectCacheControl && (
            \array_key_exists('no-store', $directives)
            || \array_key_exists('private', $directives)
            || \array_key_exists('no-cache', $directives)
        )) {
            return null;
        }

        $explicit = \array_key_exists('public', $directives)
            || \array_key_exists('s-maxage', $directives)
            || \array_key_exists('max-age', $directives);

        if ($this->options->requireExplicitCacheability && !$explicit) {
            return null;
        }

        if (!$this->options->respectCacheControl) {
            return $ttl;
        }

        $maxAge = $directives['s-maxage'] ?? $directives['max-age'] ?? null;

        if ($maxAge !== null) {
            if (\preg_match('/^\d+$/D', $maxAge) !== 1) {
                return null;
            }

            $ttl = (float) (int) $maxAge;
        }

        return $ttl;
    }

    private static function readLimited(\Psr\Http\Message\StreamInterface $body, int $limit): string
    {
        $contents = '';

        while (\strlen($contents) < $limit) {
            $chunk = $body->read(\min(65536, $limit - \strlen($contents)));

            if ($chunk === '') {
                break;
            }

            $contents .= $chunk;
        }

        return $contents;
    }

    /**
     * @return list<string>|null
     */
    private function extractVaryNames(ResponseInterface $response): ?array
    {
        $names = [];

        foreach ($response->getHeader('Vary') as $line) {
            foreach (\explode(',', $line) as $part) {
                $name = \strtolower(\trim($part));

                if ($name === '') {
                    continue;
                }

                if ($name === '*') {
                    return null;
                }

                $names[$name] = true;
            }
        }

        $list = \array_keys($names);
        \sort($list);

        return $list;
    }

    private function requestHeaderValue(ServerRequestInterface $request, string $name): string
    {
        $values = [];

        foreach ($this->headerValues($request, $name) as $value) {
            $normalized = \strtolower((string) \preg_replace('/\s+/', ' ', \trim($value)));

            if ($normalized !== '') {
                $values[] = $normalized;
            }
        }

        return \implode(', ', $values);
    }

    private function buildResponse(CacheEntry $entry, ?string $cacheValue = null): ResponseInterface
    {
        $headers = [];

        foreach ($entry->headers as $name => $values) {
            $headers[\strtolower($name)] = ['name' => $name, 'values' => $values];
        }

        if ($cacheValue !== null && $this->options->addXCacheHeader) {
            $name = $this->options->xCacheHeaderName;
            $headers[\strtolower($name)] = ['name' => $name, 'values' => [$cacheValue]];
        }

        return Response::fromTrustedParts(
            $entry->status,
            $headers,
            new Stream($entry->body),
            $entry->protocolVersion,
            $entry->reasonPhrase,
        );
    }

    private function mark(ResponseInterface $response, string $value): ResponseInterface
    {
        if (!$this->options->addXCacheHeader) {
            return $response;
        }

        return $response->withHeader($this->options->xCacheHeaderName, $value);
    }
}
