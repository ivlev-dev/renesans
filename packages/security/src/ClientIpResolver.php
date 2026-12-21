<?php

declare(strict_types=1);

namespace Renesans\Security;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Security\Internal\Host;
use Renesans\Security\Internal\IpAddress;

final class ClientIpResolver
{
    public const string UNKNOWN = 'unknown';

    private readonly TrustedProxies $trustedProxies;

    /**
     * @param TrustedProxies|array<array-key, mixed> $trustedProxies
     */
    public function __construct(TrustedProxies|array $trustedProxies = [])
    {
        $this->trustedProxies = $trustedProxies instanceof TrustedProxies
            ? $trustedProxies
            : new TrustedProxies($trustedProxies);
    }

    public function trustedProxies(): TrustedProxies
    {
        return $this->trustedProxies;
    }

    public function remoteAddress(ServerRequestInterface $request): ?string
    {
        return $this->remoteIp($request);
    }

    public function isTrustedProxy(ServerRequestInterface $request): bool
    {
        $remote = $this->remoteIp($request);

        return $remote !== null && $this->trustedProxies->isTrusted($remote);
    }

    public function clientIp(ServerRequestInterface $request): string
    {
        $remote = $this->remoteIp($request);

        if ($remote === null) {
            return self::UNKNOWN;
        }

        if (!$this->trustedProxies->isTrusted($remote)) {
            return $remote;
        }

        $forwardedChain = $this->forwardedForChain($request);

        if ($forwardedChain !== null && $forwardedChain !== []) {
            return $this->resolveChain($forwardedChain, $remote);
        }

        $xffChain = $this->xForwardedForChain($request);

        if ($xffChain !== null && $xffChain !== []) {
            return $this->resolveChain($xffChain, $remote);
        }

        $realIp = trim($request->getHeaderLine('X-Real-IP'));

        if ($realIp !== '') {
            $node = IpAddress::parseNode($realIp);

            if ($node !== null) {
                return $this->resolveChain([$node['ip']], $remote);
            }
        }

        return $remote;
    }

    public function scheme(ServerRequestInterface $request): string
    {
        $base = $this->baseScheme($request);

        if ($this->trustedProxies->isEmpty() || !$this->isTrustedProxy($request)) {
            return $base;
        }

        $elements = $this->forwardedElements($request);

        if ($elements !== null) {
            for ($index = count($elements) - 1; $index >= 0; $index--) {
                $proto = $elements[$index]->proto;

                if ($proto !== null) {
                    return $proto === 'http' || $proto === 'https' ? $proto : $base;
                }
            }
        }

        $forwardedProto = self::lastHeaderToken($request, 'X-Forwarded-Proto');

        if ($forwardedProto !== null) {
            $normalized = strtolower($forwardedProto);

            if ($normalized === 'http' || $normalized === 'https') {
                return $normalized;
            }
        }

        return $base;
    }

    public function isSecure(ServerRequestInterface $request): bool
    {
        return $this->scheme($request) === 'https';
    }

    public function host(ServerRequestInterface $request): string
    {
        $base = $this->baseParts($request)['host'];

        if ($this->trustedProxies->isEmpty() || !$this->isTrustedProxy($request)) {
            return $base;
        }

        $forwardedHost = $this->forwardedHost($request);

        if ($forwardedHost !== null) {
            $parts = Host::split($forwardedHost);

            if ($parts !== null) {
                return $parts['host'];
            }
        }

        $xForwardedHost = self::lastHeaderToken($request, 'X-Forwarded-Host');

        if ($xForwardedHost !== null) {
            $parts = Host::split($xForwardedHost);

            if ($parts !== null) {
                return $parts['host'];
            }
        }

        return $base;
    }

    public function port(ServerRequestInterface $request): int
    {
        $base = $this->baseParts($request);

        if (!$this->trustedProxies->isEmpty() && $this->isTrustedProxy($request)) {
            $forwardedHost = $this->forwardedHost($request);

            if ($forwardedHost !== null) {
                $parts = Host::split($forwardedHost);

                if ($parts !== null && $parts['port'] !== null) {
                    return $parts['port'];
                }
            }

            $xForwardedHost = self::lastHeaderToken($request, 'X-Forwarded-Host');

            if ($xForwardedHost !== null) {
                $parts = Host::split($xForwardedHost);

                if ($parts !== null && $parts['port'] !== null) {
                    return $parts['port'];
                }
            }

            $xForwardedPort = self::lastHeaderToken($request, 'X-Forwarded-Port');

            if ($xForwardedPort !== null) {
                $port = IpAddress::parsePort($xForwardedPort);

                if ($port !== null) {
                    return $port;
                }
            }
        }

        if ($base['port'] !== null) {
            return $base['port'];
        }

        return $this->scheme($request) === 'https' ? 443 : 80;
    }

    private function remoteIp(ServerRequestInterface $request): ?string
    {
        $value = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return IpAddress::normalize($value);
    }

    /**
     * @return list<ForwardedElement>|null
     */
    private function forwardedElements(ServerRequestInterface $request): ?array
    {
        $headers = $request->getHeader('Forwarded');

        if ($headers === []) {
            return null;
        }

        $raw = count($headers) === 1 ? $headers[0] : implode(', ', $headers);
        $elements = ForwardedHeader::tryParse($raw);

        return $elements === null || $elements === [] ? null : $elements;
    }

    /**
     * @return list<string>|null
     */
    private function forwardedForChain(ServerRequestInterface $request): ?array
    {
        $elements = $this->forwardedElements($request);

        if ($elements === null) {
            return null;
        }

        $chain = [];

        foreach ($elements as $element) {
            $ip = $element->forIp();

            if ($ip !== null) {
                $chain[] = $ip;
            }
        }

        return $chain;
    }

    private function forwardedHost(ServerRequestInterface $request): ?string
    {
        $elements = $this->forwardedElements($request);

        if ($elements === null) {
            return null;
        }

        for ($index = count($elements) - 1; $index >= 0; $index--) {
            $host = $elements[$index]->host;

            if ($host !== null) {
                return $host;
            }
        }

        return null;
    }

    /**
     * @return list<string>|null
     */
    private function xForwardedForChain(ServerRequestInterface $request): ?array
    {
        $headers = $request->getHeader('X-Forwarded-For');

        if ($headers === []) {
            return null;
        }

        $combined = count($headers) === 1 ? trim($headers[0]) : trim(implode(',', $headers));

        if ($combined === '') {
            return null;
        }

        if (!str_contains($combined, ',')) {
            $node = IpAddress::parseNode($combined);

            return $node === null ? null : [$node['ip']];
        }

        $chain = [];

        foreach (explode(',', $combined) as $part) {
            $part = trim($part);

            if ($part === '') {
                return null;
            }

            $node = IpAddress::parseNode($part);

            if ($node === null) {
                return null;
            }

            $chain[] = $node['ip'];
        }

        return $chain;
    }

    /**
     * @param list<string> $chain
     */
    private function resolveChain(array $chain, string $remote): string
    {
        $candidate = $remote;

        for ($index = count($chain) - 1; $index >= 0; $index--) {
            $ip = $chain[$index];

            if ($this->trustedProxies->isTrusted($ip)) {
                $candidate = $ip;
                continue;
            }

            return $ip;
        }

        return $candidate;
    }

    private function baseScheme(ServerRequestInterface $request): string
    {
        $params = $request->getServerParams();
        $https = $params['HTTPS'] ?? null;

        if (
            $https === true
            || $https === 1
            || (is_string($https) && in_array(strtolower(trim($https)), ['on', '1'], true))
        ) {
            return 'https';
        }

        if (
            $https === false
            || $https === 0
            || (is_string($https) && in_array(strtolower(trim($https)), ['off', '0'], true))
        ) {
            return 'http';
        }

        $requestScheme = $params['REQUEST_SCHEME'] ?? null;

        if (is_string($requestScheme)) {
            $normalized = strtolower(trim($requestScheme));

            if ($normalized === 'http' || $normalized === 'https') {
                return $normalized;
            }
        }

        $uriScheme = strtolower($request->getUri()->getScheme());

        if ($uriScheme === 'http' || $uriScheme === 'https') {
            return $uriScheme;
        }

        return 'http';
    }

    /**
     * @return array{host: string, port: ?int}
     */
    private function baseParts(ServerRequestInterface $request): array
    {
        $uri = $request->getUri();
        $uriHost = trim($uri->getHost());

        if ($uriHost !== '') {
            $parts = Host::split($uriHost);

            if ($parts !== null) {
                return ['host' => $parts['host'], 'port' => $uri->getPort() ?? $parts['port']];
            }
        }

        $hostHeader = trim($request->getHeaderLine('Host'));

        if ($hostHeader !== '') {
            $parts = Host::split($hostHeader);

            if ($parts !== null) {
                return ['host' => $parts['host'], 'port' => $parts['port']];
            }
        }

        return ['host' => '', 'port' => null];
    }

    private static function lastHeaderToken(ServerRequestInterface $request, string $name): ?string
    {
        $headers = $request->getHeader($name);

        if ($headers === []) {
            return null;
        }

        if (count($headers) === 1 && !str_contains($headers[0], ',')) {
            $trimmed = trim($headers[0]);

            return $trimmed === '' ? null : $trimmed;
        }

        $combined = implode(',', $headers);
        $parts = explode(',', $combined);

        for ($index = count($parts) - 1; $index >= 0; $index--) {
            $trimmed = trim($parts[$index]);

            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }
}
