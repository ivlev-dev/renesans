<?php

declare(strict_types=1);

namespace Renesans\Http\Cors;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

/**
 * PSR-15 CORS middleware with configurable origins (exact, "*" or glob
 * patterns such as "https://*.example.com"), methods, headers, credentials,
 * exposed headers and preflight handling.
 */
final class CorsMiddleware implements MiddlewareInterface
{
    private readonly CorsOptions $options;

    /** @var array<string, true> */
    private readonly array $exactOrigins;

    /** @var list<string> */
    private readonly array $originPatterns;

    private readonly bool $allowAnyOrigin;

    /** @var array<string, true> */
    private readonly array $allowedMethodsSet;

    private readonly bool $allowAnyMethod;

    /** @var array<string, true> */
    private readonly array $allowedHeadersSet;

    private readonly bool $allowAnyHeader;

    private readonly ?string $allowedMethodsHeader;

    private readonly ?string $allowedHeadersHeader;

    private readonly ?string $exposedHeadersHeader;

    private const int PREFLIGHT_CACHE_LIMIT = 512;

    private const int PREFLIGHT_CACHE_MAX_BYTES = 65536;

    /** @var array<string, array<string, string>> */
    private array $preflightCache = [];

    private int $preflightCacheBytes = 0;

    /**
     * @param CorsOptions|array<array-key, mixed> $options
     */
    public function __construct(CorsOptions|array $options = new CorsOptions())
    {
        if (\is_array($options)) {
            $options = CorsOptions::fromArray($options);
        }

        $this->options = $options;
        $exactOrigins = [];
        $originPatterns = [];
        $allowAnyOrigin = false;

        foreach ($options->allowedOrigins as $origin) {
            if ($origin === '*') {
                $allowAnyOrigin = true;
                continue;
            }

            if (!\str_contains($origin, '*')) {
                $exactOrigins[\strtolower(\rtrim($origin, '/'))] = true;
                continue;
            }

            $quoted = \preg_quote($origin, '~');
            $pattern = '~^' . \str_replace('\*', '[^/]+', $quoted) . '$~iD';

            // Invalid caller-supplied pattern is expected; failure is reported via false.
            if (@\preg_match($pattern, '') === false) {
                throw new InvalidArgumentException('Invalid CORS origin pattern: ' . $origin);
            }

            $originPatterns[] = $pattern;
        }

        $this->exactOrigins = $exactOrigins;
        $this->originPatterns = $originPatterns;
        $this->allowAnyOrigin = $allowAnyOrigin;

        $methods = [];
        $allowAnyMethod = false;

        foreach ($options->allowedMethods as $method) {
            if ($method === '*') {
                $allowAnyMethod = true;
                continue;
            }

            $methods[\strtoupper($method)] = true;
        }

        $this->allowedMethodsSet = $methods;
        $this->allowAnyMethod = $allowAnyMethod;
        $this->allowedMethodsHeader = $allowAnyMethod ? null : \implode(', ', $options->allowedMethods);

        $headers = [];
        $allowAnyHeader = false;

        foreach ($options->allowedHeaders as $header) {
            if ($header === '*') {
                $allowAnyHeader = true;
                continue;
            }

            $headers[\strtolower($header)] = true;
        }

        $this->allowedHeadersSet = $headers;
        $this->allowAnyHeader = $allowAnyHeader;
        $this->allowedHeadersHeader = (!$allowAnyHeader && $options->allowedHeaders !== [])
            ? \implode(', ', $options->allowedHeaders)
            : null;
        $this->exposedHeadersHeader = $options->exposedHeaders !== []
            ? \implode(', ', $options->exposedHeaders)
            : null;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = \trim($request->getHeaderLine('Origin'));

        if ($origin === '') {
            return $handler->handle($request);
        }

        $isPreflight = \strtoupper($request->getMethod()) === 'OPTIONS'
            && $request->hasHeader('Access-Control-Request-Method');

        if ($isPreflight) {
            if (!$this->options->preflightEnabled) {
                return $handler->handle($request);
            }

            return $this->handlePreflight($request, $origin);
        }

        $response = $handler->handle($request);

        if (!$this->isOriginAllowed($origin)) {
            return $this->appendVary($response, ['Origin']);
        }

        return $this->applyActualHeaders($response, $origin);
    }

    private function handlePreflight(ServerRequestInterface $request, string $origin): ResponseInterface
    {
        $requestedMethod = \strtoupper(\trim($request->getHeaderLine('Access-Control-Request-Method')));
        $requestedHeadersLine = \trim($request->getHeaderLine('Access-Control-Request-Headers'));
        $cacheKey = \strlen($origin) . ':' . $origin
            . '|' . \strlen($requestedMethod) . ':' . $requestedMethod
            . '|' . $requestedHeadersLine;
        $headers = $this->preflightCache[$cacheKey] ?? null;

        if ($headers === null) {
            $headers = $this->buildPreflightHeaders($origin, $requestedMethod, $requestedHeadersLine);
            $this->cachePreflight($cacheKey, $headers);
        }

        return new Response(204, $headers);
    }

    /**
     * @return array<string, string>
     */
    private function buildPreflightHeaders(string $origin, string $requestedMethod, string $requestedHeadersLine): array
    {
        $vary = 'Origin, Access-Control-Request-Method, Access-Control-Request-Headers';
        $requestedHeaders = $this->parseRequestedHeaders($requestedHeadersLine);

        $allowed = $this->isOriginAllowed($origin)
            && $this->isMethodAllowed($requestedMethod)
            && $this->areHeadersAllowed($requestedHeaders);

        if (!$allowed) {
            return ['Vary' => $vary];
        }

        $headers = [
            'Access-Control-Allow-Origin' => $this->allowOriginValue($origin),
        ];

        if ($this->options->allowCredentials) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        $headers['Access-Control-Allow-Methods'] = $this->allowAnyMethod
            ? $requestedMethod
            : ($this->allowedMethodsHeader ?? '');

        if ($requestedHeaders !== []) {
            $headers['Access-Control-Allow-Headers'] = $requestedHeadersLine === ''
                ? \implode(', ', $requestedHeaders)
                : $requestedHeadersLine;
        } elseif ($this->allowedHeadersHeader !== null) {
            $headers['Access-Control-Allow-Headers'] = $this->allowedHeadersHeader;
        }

        if ($this->options->maxAge !== null) {
            $headers['Access-Control-Max-Age'] = (string) $this->options->maxAge;
        }

        $headers['Vary'] = $vary;

        return $headers;
    }

    /**
     * @param array<string, string> $headers
     */
    private function cachePreflight(string $key, array $headers): void
    {
        $entryBytes = \strlen($key);

        foreach ($headers as $value) {
            $entryBytes += \strlen($value);
        }

        if ($entryBytes > self::PREFLIGHT_CACHE_MAX_BYTES) {
            return;
        }

        while (
            $this->preflightCache !== []
            && (
                \count($this->preflightCache) >= self::PREFLIGHT_CACHE_LIMIT
                || $this->preflightCacheBytes + $entryBytes > self::PREFLIGHT_CACHE_MAX_BYTES
            )
        ) {
            foreach ($this->preflightCache as $oldKey => $oldHeaders) {
                $oldBytes = \strlen($oldKey);

                foreach ($oldHeaders as $value) {
                    $oldBytes += \strlen($value);
                }

                $this->preflightCacheBytes -= $oldBytes;
                unset($this->preflightCache[$oldKey]);

                break;
            }
        }

        if ($this->preflightCacheBytes < 0) {
            $this->preflightCacheBytes = 0;
        }

        $this->preflightCache[$key] = $headers;
        $this->preflightCacheBytes += $entryBytes;
    }

    private function applyActualHeaders(ResponseInterface $response, string $origin): ResponseInterface
    {
        $response = $response->withHeader('Access-Control-Allow-Origin', $this->allowOriginValue($origin));

        if ($this->options->allowCredentials) {
            $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        if ($this->exposedHeadersHeader !== null) {
            $response = $response->withHeader(
                'Access-Control-Expose-Headers',
                $this->exposedHeadersHeader,
            );
        }

        return $this->appendVary($response, ['Origin']);
    }

    private function allowOriginValue(string $origin): string
    {
        if ($this->options->allowCredentials) {
            // Credentialed responses must always echo an explicitly allowlisted origin.
            if ($this->allowAnyOrigin) {
                throw new InvalidArgumentException(
                    'CORS allowCredentials cannot be combined with wildcard allowedOrigins ["*"]',
                );
            }

            return $origin;
        }

        if ($this->allowAnyOrigin) {
            return '*';
        }

        return $origin;
    }

    private function isOriginAllowed(string $origin): bool
    {
        if ($origin === '' || \preg_match('/[\x00-\x20\x7F]/', $origin) === 1 || \str_contains($origin, ',')) {
            return false;
        }

        $normalized = \strtolower(\rtrim($origin, '/'));

        if (isset($this->exactOrigins[$normalized])) {
            return true;
        }

        if ($this->allowAnyOrigin) {
            return true;
        }

        foreach ($this->originPatterns as $pattern) {
            if (\preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isMethodAllowed(string $method): bool
    {
        if ($method === '') {
            return false;
        }

        return $this->allowAnyMethod || isset($this->allowedMethodsSet[$method]);
    }

    /**
     * @param list<string> $requestedHeaders
     */
    private function areHeadersAllowed(array $requestedHeaders): bool
    {
        if ($requestedHeaders === [] || $this->allowAnyHeader) {
            return true;
        }

        foreach ($requestedHeaders as $header) {
            if (!isset($this->allowedHeadersSet[$header])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function parseRequestedHeaders(string $line): array
    {
        if ($line === '') {
            return [];
        }

        $headers = [];

        foreach (\explode(',', $line) as $part) {
            $header = \strtolower(\trim($part));

            if ($header !== '') {
                $headers[] = $header;
            }
        }

        return $headers;
    }

    /**
     * @param list<string> $tokens
     */
    private function appendVary(ResponseInterface $response, array $tokens): ResponseInterface
    {
        $varyLines = $response->getHeader('Vary');

        if ($varyLines === []) {
            return $response->withHeader('Vary', \implode(', ', $tokens));
        }

        $existing = [];

        foreach ($varyLines as $line) {
            foreach (\explode(',', $line) as $part) {
                $token = \trim($part);

                if ($token !== '') {
                    $existing[\strtolower($token)] = $token;
                }
            }
        }

        $changed = false;

        foreach ($tokens as $token) {
            $key = \strtolower($token);

            if (!isset($existing[$key])) {
                $existing[$key] = $token;
                $changed = true;
            }
        }

        if (!$changed && $existing !== []) {
            return $response;
        }

        return $response->withHeader('Vary', \implode(', ', $existing));
    }
}
