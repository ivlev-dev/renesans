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

    /** @var list<array{origin: string, regex: string|null}> */
    private readonly array $originMatchers;

    /**
     * @param CorsOptions|array<array-key, mixed> $options
     */
    public function __construct(CorsOptions|array $options = new CorsOptions())
    {
        if (\is_array($options)) {
            $options = CorsOptions::fromArray($options);
        }

        $this->options = $options;
        $matchers = [];

        foreach ($options->allowedOrigins as $origin) {
            if ($origin === '*') {
                $matchers[] = ['origin' => '*', 'regex' => null];
                continue;
            }

            if (!\str_contains($origin, '*')) {
                $matchers[] = ['origin' => $origin, 'regex' => null];
                continue;
            }

            $quoted = \preg_quote($origin, '~');
            $pattern = \str_replace('\*', '[^/]+', $quoted);

            if (@\preg_match('~^' . $pattern . '$~iD', '') === false) {
                throw new InvalidArgumentException('Invalid CORS origin pattern: ' . $origin);
            }

            $matchers[] = ['origin' => $origin, 'regex' => '~^' . $pattern . '$~iD'];
        }

        $this->originMatchers = $matchers;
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
        $vary = ['Origin', 'Access-Control-Request-Method', 'Access-Control-Request-Headers'];
        $requestedMethod = \strtoupper(\trim($request->getHeaderLine('Access-Control-Request-Method')));
        $requestedHeadersLine = \trim($request->getHeaderLine('Access-Control-Request-Headers'));
        $requestedHeaders = $this->parseRequestedHeaders($requestedHeadersLine);

        $allowed = $this->isOriginAllowed($origin)
            && $this->isMethodAllowed($requestedMethod)
            && $this->areHeadersAllowed($requestedHeaders);

        $response = new Response(204);

        if (!$allowed) {
            return $this->appendVary($response, $vary);
        }

        $response = $response->withHeader('Access-Control-Allow-Origin', $this->allowOriginValue($origin));

        if ($this->options->allowCredentials) {
            $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        $allowedMethods = \in_array('*', $this->options->allowedMethods, true)
            ? [$requestedMethod]
            : $this->options->allowedMethods;
        $response = $response->withHeader('Access-Control-Allow-Methods', \implode(', ', $allowedMethods));

        if ($requestedHeaders !== []) {
            $response = $response->withHeader(
                'Access-Control-Allow-Headers',
                $requestedHeadersLine === '' ? \implode(', ', $requestedHeaders) : $requestedHeadersLine,
            );
        } elseif (
            $this->options->allowedHeaders !== []
            && !\in_array('*', $this->options->allowedHeaders, true)
        ) {
            $response = $response->withHeader(
                'Access-Control-Allow-Headers',
                \implode(', ', $this->options->allowedHeaders),
            );
        }

        if ($this->options->maxAge !== null) {
            $response = $response->withHeader('Access-Control-Max-Age', (string) $this->options->maxAge);
        }

        return $this->appendVary($response, $vary);
    }

    private function applyActualHeaders(ResponseInterface $response, string $origin): ResponseInterface
    {
        $response = $response->withHeader('Access-Control-Allow-Origin', $this->allowOriginValue($origin));

        if ($this->options->allowCredentials) {
            $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        if ($this->options->exposedHeaders !== []) {
            $response = $response->withHeader(
                'Access-Control-Expose-Headers',
                \implode(', ', $this->options->exposedHeaders),
            );
        }

        return $this->appendVary($response, ['Origin']);
    }

    private function allowOriginValue(string $origin): string
    {
        if (!$this->options->allowCredentials && \in_array('*', $this->options->allowedOrigins, true)) {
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

        foreach ($this->originMatchers as $matcher) {
            if ($matcher['regex'] !== null) {
                if (\preg_match($matcher['regex'], $normalized) === 1) {
                    return true;
                }

                continue;
            }

            if ($matcher['origin'] === '*' || $matcher['origin'] === $normalized) {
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

        if (\in_array('*', $this->options->allowedMethods, true)) {
            return true;
        }

        return \in_array($method, $this->options->allowedMethods, true);
    }

    /**
     * @param list<string> $requestedHeaders
     */
    private function areHeadersAllowed(array $requestedHeaders): bool
    {
        if ($requestedHeaders === []) {
            return true;
        }

        if (\in_array('*', $this->options->allowedHeaders, true)) {
            return true;
        }

        foreach ($requestedHeaders as $header) {
            if (!\in_array($header, $this->options->allowedHeaders, true)) {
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
        $existing = [];

        foreach ($response->getHeader('Vary') as $line) {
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
