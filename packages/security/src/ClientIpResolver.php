<?php

declare(strict_types=1);

namespace Renesans\Security;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Security\Internal\Host;
use Renesans\Security\Internal\IpAddress;

final class ClientIpResolver
{
    public const string UNKNOWN = 'unknown';

    public const string HEADER_STRICT = 'strict';

    public const string HEADER_FORWARDED = 'forwarded';

    public const string HEADER_X_FORWARDED = 'x-forwarded';

    public const string HEADER_X_REAL_IP = 'x-real-ip';

    private const array HEADER_MODES = [
        self::HEADER_STRICT,
        self::HEADER_FORWARDED,
        self::HEADER_X_FORWARDED,
        self::HEADER_X_REAL_IP,
    ];

    private readonly TrustedProxies $trustedProxies;

    /**
     * @var \WeakMap<ServerRequestInterface, array{family: ?string, elements: list<ForwardedElement>|null}>
     */
    private \WeakMap $requestCache;

    /**
     * @param TrustedProxies|array<array-key, mixed> $trustedProxies
     */
    public function __construct(
        TrustedProxies|array $trustedProxies = [],
        private readonly string $headerMode = self::HEADER_STRICT,
    ) {
        if (!in_array($this->headerMode, self::HEADER_MODES, true)) {
            throw new InvalidArgumentException('Unsupported forwarded header trust mode.');
        }

        $this->trustedProxies = $trustedProxies instanceof TrustedProxies
            ? $trustedProxies
            : new TrustedProxies($trustedProxies);
        $this->requestCache = new \WeakMap();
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

        if ($this->trustedProxies->isEmpty() || !$this->trustedProxies->isTrusted($remote)) {
            return $remote;
        }

        $family = $this->headerFamily($request);

        if ($family === self::HEADER_FORWARDED) {
            $chain = $this->forwardedForChain($request);

            return $chain !== null && $chain !== [] ? $this->resolveChain($chain, $remote) : $remote;
        }

        if ($family === self::HEADER_X_FORWARDED) {
            $chain = $this->xForwardedForChain($request);

            return $chain !== null && $chain !== [] ? $this->resolveChain($chain, $remote) : $remote;
        }

        if ($family === self::HEADER_X_REAL_IP) {
            $raw = $request->getHeaderLine('X-Real-IP');
            $node = IpAddress::parseNode($raw);

            return $node !== null ? $this->resolveChain([$node['ip']], $remote) : $remote;
        }

        return $remote;
    }

    public function scheme(ServerRequestInterface $request): string
    {
        $base = $this->baseScheme($request);

        if ($this->trustedProxies->isEmpty() || !$this->isTrustedProxy($request)) {
            return $base;
        }

        $family = $this->headerFamily($request);

        if ($family === self::HEADER_FORWARDED) {
            $elements = $this->forwardedElements($request);

            if ($elements === null || $elements === []) {
                return $base;
            }

            $proto = $elements[count($elements) - 1]->proto;

            return $proto === 'http' || $proto === 'https' ? $proto : $base;
        }

        if ($family === self::HEADER_X_FORWARDED) {
            $forwardedProto = self::lastHeaderToken($request, 'X-Forwarded-Proto');

            if ($forwardedProto !== null) {
                $normalized = strtolower($forwardedProto);

                if ($normalized === 'http' || $normalized === 'https') {
                    return $normalized;
                }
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

        $family = $this->headerFamily($request);

        if ($family === self::HEADER_FORWARDED) {
            $forwardedHost = $this->forwardedLastHost($request);

            if ($forwardedHost !== null) {
                $parts = Host::split($forwardedHost);

                if ($parts !== null) {
                    return $parts['host'];
                }
            }

            return $base;
        }

        if ($family === self::HEADER_X_FORWARDED) {
            $xForwardedHost = self::lastHeaderToken($request, 'X-Forwarded-Host');

            if ($xForwardedHost !== null) {
                $parts = Host::split($xForwardedHost);

                if ($parts !== null) {
                    return $parts['host'];
                }
            }
        }

        return $base;
    }

    public function port(ServerRequestInterface $request): int
    {
        $base = $this->baseParts($request);

        if (!$this->trustedProxies->isEmpty() && $this->isTrustedProxy($request)) {
            $family = $this->headerFamily($request);

            if ($family === self::HEADER_FORWARDED) {
                $forwardedHost = $this->forwardedLastHost($request);

                if ($forwardedHost !== null) {
                    $parts = Host::split($forwardedHost);

                    if ($parts !== null && $parts['port'] !== null) {
                        return $parts['port'];
                    }
                }
            } elseif ($family === self::HEADER_X_FORWARDED) {
                $xForwardedHostRaw = $request->getHeader('X-Forwarded-Host');
                $allowPortFallback = true;

                if ($xForwardedHostRaw !== []) {
                    $xForwardedHost = self::lastHeaderToken($request, 'X-Forwarded-Host');
                    $hostParts = $xForwardedHost !== null ? Host::split($xForwardedHost) : null;

                    if ($hostParts === null) {
                        $allowPortFallback = false;
                    } elseif ($hostParts['port'] !== null) {
                        return $hostParts['port'];
                    }
                }

                if ($allowPortFallback) {
                    $xForwardedPort = self::lastHeaderToken($request, 'X-Forwarded-Port');

                    if ($xForwardedPort !== null) {
                        $port = IpAddress::parsePort($xForwardedPort);

                        if ($port !== null) {
                            return $port;
                        }
                    }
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

    private function headerFamily(ServerRequestInterface $request): ?string
    {
        $cached = $this->requestCache[$request] ?? null;

        if ($cached !== null) {
            return $cached['family'];
        }

        $family = $this->resolveHeaderFamily($request);
        $elements = $family === self::HEADER_FORWARDED ? $this->parseForwardedElements($request) : null;
        $this->requestCache[$request] = ['family' => $family, 'elements' => $elements];

        return $family;
    }

    private function resolveHeaderFamily(ServerRequestInterface $request): ?string
    {
        if ($this->headerMode !== self::HEADER_STRICT) {
            return $this->headerMode;
        }

        $families = [];

        if ($request->getHeader('Forwarded') !== []) {
            $families[] = self::HEADER_FORWARDED;
        }

        if (
            $request->getHeader('X-Forwarded-For') !== []
            || $request->getHeader('X-Forwarded-Proto') !== []
            || $request->getHeader('X-Forwarded-Host') !== []
            || $request->getHeader('X-Forwarded-Port') !== []
        ) {
            $families[] = self::HEADER_X_FORWARDED;
        }

        if ($request->getHeader('X-Real-IP') !== []) {
            $families[] = self::HEADER_X_REAL_IP;
        }

        return count($families) === 1 ? $families[0] : null;
    }

    /**
     * @return list<ForwardedElement>|null
     */
    private function forwardedElements(ServerRequestInterface $request): ?array
    {
        $cached = $this->requestCache[$request] ?? null;

        if ($cached !== null) {
            return $cached['elements'];
        }

        $this->headerFamily($request);
        $cached = $this->requestCache[$request] ?? null;

        return $cached === null ? null : $cached['elements'];
    }

    /**
     * @return list<ForwardedElement>|null
     */
    private function parseForwardedElements(ServerRequestInterface $request): ?array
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

    private function forwardedLastHost(ServerRequestInterface $request): ?string
    {
        $elements = $this->forwardedElements($request);

        if ($elements === null || $elements === []) {
            return null;
        }

        return $elements[count($elements) - 1]->host;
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
