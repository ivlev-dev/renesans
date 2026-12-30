<?php

declare(strict_types=1);

namespace Renesans\Observability\Security;

use InvalidArgumentException;

final readonly class EndpointAccessOptions
{
    public const array DEFAULT_PROTECTED_PATHS = ['/metrics', '/health', '/health/live', '/health/ready'];

    public bool $public;

    /** @var list<string> */
    public array $publicPaths;

    /** @var list<string> */
    public array $protectedPaths;

    public ?string $bearerToken;

    public ?string $basicUsername;

    public ?string $basicPassword;

    /** @var list<string> */
    public array $ipAllowlist;

    /** @var list<string> */
    public array $trustedProxies;

    /**
     * @param list<string> $publicPaths
     * @param list<string> $protectedPaths
     * @param list<string> $ipAllowlist
     * @param list<string> $trustedProxies
     */
    public function __construct(
        bool $public = false,
        array $publicPaths = [],
        array $protectedPaths = self::DEFAULT_PROTECTED_PATHS,
        ?string $bearerToken = null,
        ?string $basicUsername = null,
        ?string $basicPassword = null,
        array $ipAllowlist = [],
        array $trustedProxies = [],
    ) {
        if ($bearerToken !== null && trim($bearerToken) === '') {
            throw new InvalidArgumentException('Bearer token must not be empty');
        }

        if (($basicUsername === null) !== ($basicPassword === null)) {
            throw new InvalidArgumentException('Both basicUsername and basicPassword must be provided together');
        }

        if ($basicUsername !== null && ($basicUsername === '' || $basicPassword === '')) {
            throw new InvalidArgumentException('Basic credentials must not be empty');
        }

        $this->public = $public;
        $this->publicPaths = self::normalizePaths($publicPaths, 'publicPaths');
        $this->protectedPaths = self::normalizePaths($protectedPaths, 'protectedPaths');
        $this->bearerToken = $bearerToken;
        $this->basicUsername = $basicUsername;
        $this->basicPassword = $basicPassword;
        $this->ipAllowlist = self::normalizeIpList($ipAllowlist, 'ipAllowlist');
        $this->trustedProxies = self::normalizeIpList($trustedProxies, 'trustedProxies');
    }

    public function hasCredentials(): bool
    {
        return $this->bearerToken !== null || $this->basicUsername !== null;
    }

    public function hasIpAllowlist(): bool
    {
        return $this->ipAllowlist !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'public' => $this->public,
            'publicPaths' => $this->publicPaths,
            'protectedPaths' => $this->protectedPaths,
            'bearerToken' => $this->bearerToken === null ? null : '[redacted]',
            'basicUsername' => $this->basicUsername,
            'basicPassword' => $this->basicPassword === null ? null : '[redacted]',
            'ipAllowlist' => $this->ipAllowlist,
            'trustedProxies' => $this->trustedProxies,
        ];
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private static function normalizePaths(array $paths, string $name): array
    {
        $normalized = [];

        foreach ($paths as $path) {
            if (!self::isString($path) || trim($path) === '' || !str_starts_with(trim($path), '/')) {
                throw new InvalidArgumentException($name . ' must contain absolute paths starting with "/"');
            }

            if (strcspn($path, "?#\r\n") !== strlen($path)) {
                throw new InvalidArgumentException($name . ' paths must not contain query, fragment or control characters');
            }

            $trimmed = trim($path);
            $trimmed = $trimmed === '/' ? '/' : rtrim($trimmed, '/');
            $normalized[$trimmed] = $trimmed;
        }

        return array_values($normalized);
    }

    /**
     * @param list<string> $entries
     * @return list<string>
     */
    private static function normalizeIpList(array $entries, string $name): array
    {
        $normalized = [];

        foreach ($entries as $entry) {
            if (!self::isString($entry) || !self::isValidIpOrCidr(trim($entry))) {
                throw new InvalidArgumentException($name . ' must contain valid IP addresses or CIDR ranges');
            }

            $trimmed = trim($entry);
            $normalized[$trimmed] = $trimmed;
        }

        return array_values($normalized);
    }

    private static function isString(mixed $value): bool
    {
        return is_string($value);
    }

    private static function isValidIpOrCidr(string $pattern): bool
    {
        if ($pattern === '') {
            return false;
        }

        $bits = null;
        $ip = $pattern;

        if (str_contains($pattern, '/')) {
            $parts = explode('/', $pattern);

            if (count($parts) !== 2 || preg_match('/^\d+$/', $parts[1]) !== 1) {
                return false;
            }

            $ip = $parts[0];
            $bits = (int) $parts[1];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $bits === null || ($bits >= 0 && $bits <= 32);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $bits === null || ($bits >= 0 && $bits <= 128);
        }

        return false;
    }
}
