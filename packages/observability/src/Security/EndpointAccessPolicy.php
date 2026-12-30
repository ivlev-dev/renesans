<?php

declare(strict_types=1);

namespace Renesans\Observability\Security;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;

final class EndpointAccessPolicy
{
    public function __construct(private readonly EndpointAccessOptions $options)
    {
    }

    public function options(): EndpointAccessOptions
    {
        return $this->options;
    }

    public function isProtectedPath(string $path): bool
    {
        if ($this->options->public) {
            return false;
        }

        $normalized = self::normalizeRequestPath($path);

        if (self::pathMatchesAny($normalized, $this->options->publicPaths)) {
            return false;
        }

        return self::pathMatchesAny($normalized, $this->options->protectedPaths);
    }

    public function allows(ServerRequestInterface $request, bool $pathAware = true): bool
    {
        if ($this->options->public) {
            return true;
        }

        $path = self::normalizeRequestPath($request->getUri()->getPath());

        if (self::pathMatchesAny($path, $this->options->publicPaths)) {
            return true;
        }

        if ($pathAware && !self::pathMatchesAny($path, $this->options->protectedPaths)) {
            return true;
        }

        if ($this->ipAllowed($request)) {
            return true;
        }

        return $this->credentialsAllowed($request);
    }

    public function enforce(ServerRequestInterface $request, bool $pathAware = true): ?ResponseInterface
    {
        if ($this->allows($request, $pathAware)) {
            return null;
        }

        return $this->denialResponse();
    }

    private function denialResponse(): ResponseInterface
    {
        if ($this->options->hasCredentials()) {
            $challenge = $this->options->bearerToken !== null
                ? 'Bearer realm="observability"'
                : 'Basic realm="observability"';

            return new Response(
                401,
                [
                    'Content-Type' => 'application/json',
                    'Cache-Control' => 'no-store',
                    'WWW-Authenticate' => $challenge,
                ],
                '{"error":"unauthorized"}',
            );
        }

        return new Response(
            403,
            [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'no-store',
            ],
            '{"error":"forbidden"}',
        );
    }

    private function credentialsAllowed(ServerRequestInterface $request): bool
    {
        if (!$this->options->hasCredentials()) {
            return false;
        }

        $header = trim($request->getHeaderLine('Authorization'));

        if ($header === '') {
            return false;
        }

        if (
            $this->options->bearerToken !== null
            && preg_match('/^Bearer\s+(.+)$/i', $header, $matches) === 1
            && self::constantTimeEquals($this->options->bearerToken, trim($matches[1]))
        ) {
            return true;
        }

        if (
            $this->options->basicUsername !== null
            && $this->options->basicPassword !== null
            && preg_match('/^Basic\s+(.+)$/i', $header, $matches) === 1
        ) {
            $decoded = base64_decode(trim($matches[1]), true);

            if ($decoded === false || !str_contains($decoded, ':')) {
                return false;
            }

            [$username, $password] = explode(':', $decoded, 2);

            return self::constantTimeEquals($this->options->basicUsername, $username)
                && self::constantTimeEquals($this->options->basicPassword, $password);
        }

        return false;
    }

    private function ipAllowed(ServerRequestInterface $request): bool
    {
        if ($this->options->ipAllowlist === []) {
            return false;
        }

        $clientIp = self::clientIp($request, $this->options->trustedProxies);

        if ($clientIp === null) {
            return false;
        }

        foreach ($this->options->ipAllowlist as $pattern) {
            if (self::ipMatches($clientIp, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $trustedProxies
     */
    private static function clientIp(ServerRequestInterface $request, array $trustedProxies): ?string
    {
        $serverParams = $request->getServerParams();
        $remote = $serverParams['REMOTE_ADDR'] ?? null;
        $remote = is_string($remote) ? trim($remote) : null;

        if ($remote === null || filter_var($remote, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        if ($trustedProxies !== [] && self::matchesAnyIp($remote, $trustedProxies)) {
            $forwarded = $request->getHeaderLine('X-Forwarded-For');

            if ($forwarded !== '') {
                $chain = array_reverse(array_map('trim', explode(',', $forwarded)));

                foreach ($chain as $candidate) {
                    if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                        continue;
                    }

                    if (!self::matchesAnyIp($candidate, $trustedProxies)) {
                        return $candidate;
                    }
                }

                foreach ($chain as $candidate) {
                    if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                        return $candidate;
                    }
                }
            }
        }

        return $remote;
    }

    /**
     * @param list<string> $patterns
     */
    private static function matchesAnyIp(string $ip, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (self::ipMatches($ip, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private static function ipMatches(string $ip, string $pattern): bool
    {
        $bits = null;
        $network = $pattern;

        if (str_contains($pattern, '/')) {
            [$network, $bitsRaw] = explode('/', $pattern, 2);
            $bits = (int) $bitsRaw;
        }

        $packedIp = inet_pton($ip);
        $packedNetwork = inet_pton($network);

        if ($packedIp === false || $packedNetwork === false || strlen($packedIp) !== strlen($packedNetwork)) {
            return false;
        }

        if ($bits === null) {
            return hash_equals($packedNetwork, $packedIp);
        }

        $maxBits = strlen($packedIp) * 8;

        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }

    private static function constantTimeEquals(string $expected, string $actual): bool
    {
        return hash_equals(hash('sha256', $expected), hash('sha256', $actual));
    }

    private static function normalizeRequestPath(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }

        return str_starts_with($path, '/') ? rtrim($path, '/') : '/' . rtrim($path, '/');
    }

    /**
     * @param list<string> $patterns
     */
    private static function pathMatchesAny(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($path === $pattern || ($pattern !== '/' && str_starts_with($path, $pattern . '/'))) {
                return true;
            }
        }

        return false;
    }
}
