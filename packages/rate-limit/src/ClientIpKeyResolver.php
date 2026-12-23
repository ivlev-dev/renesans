<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Psr\Http\Message\ServerRequestInterface;

final class ClientIpKeyResolver implements RateLimitKeyResolverInterface
{
    private const string UNKNOWN = 'unknown';

    /**
     * @var list<array{binary: string, mask: string}>
     */
    private readonly array $trustedProxies;

    /**
     * @param array<array-key, mixed> $trustedProxies
     */
    public function __construct(array $trustedProxies = [])
    {
        $normalized = [];

        foreach ($trustedProxies as $proxy) {
            if (!\is_string($proxy) || \trim($proxy) === '') {
                throw new InvalidRateLimitException('Trusted proxy address must be a non-empty string');
            }

            $normalized[] = self::parseTrustedProxy(\trim($proxy));
        }

        $this->trustedProxies = $normalized;
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $params = $request->getServerParams();
        $remoteRaw = $params['REMOTE_ADDR'] ?? null;
        $remoteRaw = \is_string($remoteRaw) ? \trim($remoteRaw) : '';

        if ($remoteRaw === '') {
            return self::UNKNOWN;
        }

        if ($this->trustedProxies === []) {
            $ipv4 = \filter_var($remoteRaw, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4);

            if (\is_string($ipv4)) {
                return $ipv4;
            }

            return self::parseIpNode($remoteRaw) ?? self::UNKNOWN;
        }

        $remote = self::parseIpNodeWithBinary($remoteRaw);

        if ($remote === null) {
            return self::UNKNOWN;
        }

        if (!$this->isTrustedProxyBinary($remote[1])) {
            return $remote[0];
        }

        $chain = $this->xForwardedForChain($request);

        if ($chain !== []) {
            return $this->resolveChain($chain, $remote[0]);
        }

        $realIp = self::parseIpNodeWithBinary($request->getHeaderLine('X-Real-IP'));

        if ($realIp !== null) {
            return $this->resolveChain([$realIp], $remote[0]);
        }

        return $remote[0];
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function xForwardedForChain(ServerRequestInterface $request): array
    {
        $headers = $request->getHeader('X-Forwarded-For');

        if ($headers === []) {
            return [];
        }

        $combined = \count($headers) === 1 ? $headers[0] : \implode(',', $headers);
        $chain = [];

        foreach (\explode(',', $combined) as $part) {
            $ip = self::parseIpNodeWithBinary($part);

            if ($ip !== null) {
                $chain[] = $ip;
            }
        }

        return $chain;
    }

    /**
     * @param list<array{0: string, 1: string}> $chain
     */
    private function resolveChain(array $chain, string $remote): string
    {
        $candidate = $remote;

        for ($index = \count($chain) - 1; $index >= 0; $index--) {
            [$ip, $binary] = $chain[$index];

            if ($this->isTrustedProxyBinary($binary)) {
                $candidate = $ip;
                continue;
            }

            return $ip;
        }

        return $candidate;
    }

    private function isTrustedProxyBinary(string $binary): bool
    {
        foreach ($this->trustedProxies as $proxy) {
            if (\strlen($binary) !== \strlen($proxy['binary'])) {
                continue;
            }

            if (($binary & $proxy['mask']) === $proxy['binary']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{binary: string, mask: string}
     */
    private static function parseTrustedProxy(string $value): array
    {
        if (\strpbrk($value, " \t\r\n;,[]%") !== false) {
            throw new InvalidRateLimitException('Trusted proxy address must be a valid IP address or CIDR range');
        }

        $slash = \strpos($value, '/');
        $hasPrefix = $slash !== false;
        $prefix = 0;

        if ($hasPrefix) {
            if (\strpos($value, '/', $slash + 1) !== false) {
                throw new InvalidRateLimitException('Trusted proxy address must be a valid IP address or CIDR range');
            }

            $address = \trim(\substr($value, 0, $slash));
            $prefixRaw = \trim(\substr($value, $slash + 1));

            if ($prefixRaw === '' || \strlen($prefixRaw) > 3 || !\ctype_digit($prefixRaw)) {
                throw new InvalidRateLimitException('Trusted proxy address must be a valid IP address or CIDR range');
            }

            $prefix = (int) $prefixRaw;
        } else {
            $address = \trim($value);
        }

        $binary = \inet_pton($address);

        if ($binary === false) {
            throw new InvalidRateLimitException('Trusted proxy address must be a valid IP address or CIDR range');
        }

        if (\strlen($binary) === 16) {
            $mapped = self::mappedIpv4($binary);

            if ($mapped !== null) {
                if (!$hasPrefix) {
                    $binary = $mapped;
                } elseif ($prefix >= 96) {
                    $binary = $mapped;
                    $prefix -= 96;
                }
            }
        }

        $length = \strlen($binary);
        $maxPrefix = $length * 8;
        $prefixLength = $hasPrefix ? $prefix : $maxPrefix;

        if ($prefixLength < 0 || $prefixLength > $maxPrefix) {
            throw new InvalidRateLimitException('Trusted proxy address must be a valid IP address or CIDR range');
        }

        $mask = self::maskFor($prefixLength, $length);

        return ['binary' => $binary & $mask, 'mask' => $mask];
    }

    private static function maskFor(int $prefixLength, int $length): string
    {
        $fullBytes = \intdiv($prefixLength, 8);

        if ($fullBytes >= $length) {
            return \str_repeat(\chr(0xFF), $length);
        }

        $mask = \str_repeat(\chr(0xFF), $fullBytes);
        $remainingBits = $prefixLength % 8;

        if ($remainingBits > 0) {
            $mask .= \chr((0xFF << (8 - $remainingBits)) & 0xFF);
        }

        $missing = $length - \strlen($mask);

        if ($missing > 0) {
            $mask .= \str_repeat(\chr(0), $missing);
        }

        return $mask;
    }

    private static function parseIpNode(string $value): ?string
    {
        return self::parseIpNodeWithBinary($value)[0] ?? null;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function parseIpNodeWithBinary(string $value): ?array
    {
        $value = \trim($value);

        if ($value === '') {
            return null;
        }

        $ipv4 = \filter_var($value, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4);

        if (\is_string($ipv4)) {
            $binary = \inet_pton($ipv4);

            if ($binary !== false) {
                return [$ipv4, $binary];
            }
        }

        if ($value[0] === '[') {
            $end = \strpos($value, ']');

            if ($end === false) {
                return null;
            }

            $host = \substr($value, 1, $end - 1);
            $binary = \inet_pton($host);

            if ($binary === false || \strlen($binary) !== 16) {
                return null;
            }

            $rest = \substr($value, $end + 1);

            if ($rest !== '') {
                if ($rest[0] !== ':') {
                    return null;
                }

                if (!self::isValidPort(\substr($rest, 1))) {
                    return null;
                }
            }

            $binary = self::normalizeBinary($binary);
            $normalized = \inet_ntop($binary);

            return $normalized === false ? null : [$normalized, $binary];
        }

        $binary = \inet_pton($value);

        if ($binary !== false) {
            $binary = self::normalizeBinary($binary);
            $normalized = \inet_ntop($binary);

            return $normalized === false ? null : [$normalized, $binary];
        }

        $colon = \strrpos($value, ':');

        if ($colon === false) {
            return null;
        }

        $host = \substr($value, 0, $colon);
        $port = \substr($value, $colon + 1);

        if (!self::isValidPort($port)) {
            return null;
        }

        $hostIpv4 = \filter_var($host, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4);

        if (!\is_string($hostIpv4)) {
            return null;
        }

        $hostBinary = \inet_pton($hostIpv4);

        if ($hostBinary === false) {
            return null;
        }

        return [$hostIpv4, $hostBinary];
    }

    private static function isValidPort(string $value): bool
    {
        if ($value === '' || \strlen($value) > 5 || !\ctype_digit($value)) {
            return false;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535;
    }

    private static function normalizeBinary(string $binary): string
    {
        if (\strlen($binary) === 16) {
            return self::mappedIpv4($binary) ?? $binary;
        }

        return $binary;
    }

    private static function mappedIpv4(string $binary): ?string
    {
        if (\strlen($binary) !== 16) {
            return null;
        }

        $prefix = \str_repeat(\chr(0), 10) . \chr(0xFF) . \chr(0xFF);

        if (\substr($binary, 0, 12) !== $prefix) {
            return null;
        }

        return \substr($binary, 12, 4);
    }
}
