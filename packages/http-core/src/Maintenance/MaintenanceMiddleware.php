<?php

declare(strict_types=1);

namespace Renesans\Http\Maintenance;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Internal\PathNormalizer;
use Renesans\Http\Maintenance\Internal\IpMatcher;
use Renesans\Http\Message\Response;

/**
 * PSR-15 maintenance mode gate.
 *
 * When maintenance is enabled, requests receive 503 with Retry-After and
 * Cache-Control: no-store. Bypass is available for allowlisted IP/CIDR
 * addresses (optionally resolving clients behind trusted proxies), a shared
 * secret supplied via header, query or cookie, health paths and exceptPaths.
 *
 * Upgrade handshakes also pass through this middleware and are rejected during
 * maintenance unless their path is explicitly excepted.
 */
final class MaintenanceMiddleware implements MiddlewareInterface
{
    private readonly MaintenanceOptions $options;

    private readonly IpMatcher $allowMatcher;

    private readonly IpMatcher $trustedProxyMatcher;

    public function __construct(
        private readonly MaintenanceMode $mode,
        ?MaintenanceOptions $options = null,
    ) {
        $this->options = $options ?? new MaintenanceOptions();
        $this->allowMatcher = new IpMatcher($this->options->allowIps);
        $this->trustedProxyMatcher = new IpMatcher($this->options->trustedProxies);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->mode->isEnabled()) {
            return $handler->handle($request);
        }

        $rawPath = $request->getUri()->getPath();

        if ($rawPath === '') {
            $rawPath = '/';
        }

        $path = PathNormalizer::normalize($rawPath);

        if ($this->isBypassed($request, $path, PathNormalizer::isSuspicious($rawPath))) {
            return $handler->handle($request);
        }

        return $this->maintenanceResponse($request);
    }

    private function isBypassed(ServerRequestInterface $request, string $path, bool $suspiciousPath = false): bool
    {
        if (!$suspiciousPath && $this->isExceptedPath($request, $path)) {
            return true;
        }

        $clientIp = $this->resolveClientIp($request);

        if ($clientIp !== '' && $this->allowMatcher->matchesAny($clientIp)) {
            return true;
        }

        return $this->hasValidSecret($request);
    }

    private function isExceptedPath(ServerRequestInterface $request, string $path): bool
    {
        $route = $request->getAttribute('_route');
        $normalizedRoute = is_string($route) && $route !== ''
            ? PathNormalizer::normalize($route)
            : null;

        foreach ($this->options->exceptPaths as $pattern) {
            if (fnmatch($pattern, $path)) {
                return true;
            }

            if ($normalizedRoute !== null && fnmatch($pattern, $normalizedRoute)) {
                return true;
            }
        }

        return false;
    }

    private function resolveClientIp(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        $remote = $serverParams['REMOTE_ADDR'] ?? null;
        $remote = is_string($remote) ? $remote : '';
        $normalizedRemote = IpMatcher::normalize($remote);

        if ($normalizedRemote === null) {
            return '';
        }

        if (
            $this->options->trustedProxies === []
            || !$this->trustedProxyMatcher->matchesAny($normalizedRemote)
        ) {
            return $normalizedRemote;
        }

        $forwarded = $request->getHeader('X-Forwarded-For');

        if ($forwarded === []) {
            return $normalizedRemote;
        }

        $chain = [];

        foreach ($forwarded as $line) {
            foreach (explode(',', $line) as $part) {
                $candidate = trim($part);

                if ($candidate === '') {
                    continue;
                }

                $normalized = IpMatcher::normalize($candidate);

                if ($normalized === null) {
                    return $normalizedRemote;
                }

                $chain[] = $normalized;
            }
        }

        if ($chain === []) {
            return $normalizedRemote;
        }

        $candidate = $normalizedRemote;

        for ($index = count($chain) - 1; $index >= 0; $index--) {
            $ip = $chain[$index];

            if ($this->trustedProxyMatcher->matchesAny($ip)) {
                $candidate = $ip;
                continue;
            }

            return $ip;
        }

        return $candidate;
    }

    private function hasValidSecret(ServerRequestInterface $request): bool
    {
        $secret = $this->options->secret;

        if ($secret === null) {
            return false;
        }

        foreach ($request->getHeader($this->options->secretHeader) as $value) {
            if ($value !== '' && hash_equals($secret, $value)) {
                return true;
            }
        }

        $query = $request->getQueryParams();
        $querySecret = $query[$this->options->secretQuery] ?? null;

        if (!is_string($querySecret)) {
            $rawQuery = $request->getUri()->getQuery();

            if ($rawQuery !== '') {
                $parsed = [];
                parse_str($rawQuery, $parsed);
                $candidate = $parsed[$this->options->secretQuery] ?? null;
                $querySecret = is_string($candidate) ? $candidate : null;
            }
        }

        if (is_string($querySecret) && $querySecret !== '' && hash_equals($secret, $querySecret)) {
            return true;
        }

        $cookies = $request->getCookieParams();
        $cookieSecret = $cookies[$this->options->secretCookie] ?? null;

        return is_string($cookieSecret) && $cookieSecret !== '' && hash_equals($secret, $cookieSecret);
    }

    private function maintenanceResponse(ServerRequestInterface $request): ResponseInterface
    {
        $headers = [
            'Retry-After' => $this->options->retryAfterHeader(),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($this->prefersHtml($request)) {
            $headers['Content-Type'] = 'text/html; charset=UTF-8';
            $body = $this->renderHtml();
        } else {
            $headers['Content-Type'] = 'application/problem+json';
            $body = $this->renderJson();
        }

        return new Response(503, $headers, $body);
    }

    private function prefersHtml(ServerRequestInterface $request): bool
    {
        $accept = strtolower($request->getHeaderLine('Accept'));

        if ($accept === '' || !str_contains($accept, 'text/html')) {
            return false;
        }

        return !str_contains($accept, 'application/json')
            && !str_contains($accept, 'application/problem+json');
    }

    private function renderJson(): string
    {
        $payload = [
            'type' => 'about:blank',
            'title' => $this->options->title,
            'status' => 503,
            'detail' => $this->options->message,
        ];

        try {
            return json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            );
        } catch (JsonException) {
            return '{"type":"about:blank","title":"Service Unavailable","status":503,"detail":"Service temporarily unavailable"}';
        }
    }

    private function renderHtml(): string
    {
        $title = self::e($this->options->title);
        $message = self::e($this->options->message);
        $retryAfter = self::e($this->options->retryAfterHeader());

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>503 ' . $title . '</title>'
            . '<style>body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#f5f5f5;color:#1f2937;display:flex;align-items:center;justify-content:center;min-height:100vh}'
            . '.box{max-width:640px;padding:2rem 2.5rem;background:#fff;border-radius:8px;box-shadow:0 1px 4px rgba(0,0,0,.12)}'
            . 'h1{margin:0 0 .5rem;font-size:1.8rem}p{margin:0 0 .5rem;color:#4b5563}.meta{font-size:.9rem;color:#6b7280}</style></head>'
            . '<body><div class="box"><h1>503 ' . $title . '</h1><p>' . $message . '</p>'
            . '<p class="meta">Retry-After: ' . $retryAfter . '</p></div></body></html>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
