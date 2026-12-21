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
        $remote = $remoteRaw === '' ? null : self::parseIpNode($remoteRaw);

        if ($remote === null) {
            return self::UNKNOWN;
        }

        if (!$this->isTrustedProxy($remote)) {
            return $remote;
        }

        $chain = $this->xForwardedForChain($request);

        if ($chain !== []) {
            return $this->resolveChain($chain, $remote);
        }

        $realIp = self::parseIpNode($request->getHeaderLine('X-Real-IP'));

        if ($realIp !== null) {
            return $this->resolveChain([$realIp], $remote);
        }

        return $remote;
    }

    /**
     * @return list<string>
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
            $ip = self::parseIpNode($part);

            if ($ip !== null) {
                $chain[] = $ip;
            }
        }

        return $chain;
    }

    /**
     * @param list<string> $chain
     */
    private function resolveChain(array $chain, string $remote): string
    {
        $candidate = $remote;

        for ($index = \count($chain) - 1; $index >= 0; $index--) {
            $ip = $chain[$index];

            if ($this->isTrustedProxy($ip)) {
                $candidate = $ip;
                continue;
            }

            return $ip;
        }

        return $candidate;
    }

    private function isTrustedProxy(string $ip): bool
    {
        if ($this->trustedProxies === []) {
            return false;
        }

        $binary = self::toBinary($ip);

        if ($binary === null) {
            return false;
        }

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

        $binary = @\inet_pton($address);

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
        $value = \trim($value);

        if ($value === '') {
            return null;
        }

        if ($value[0] === '[') {
            $end = \strpos($value, ']');

            if ($end === false) {
                return null;
            }

            $host = \substr($value, 1, $end - 1);
            $binary = @\inet_pton($host);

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

            return self::binaryToString($binary);
        }

        $binary = @\inet_pton($value);

        if ($binary !== false) {
            return self::binaryToString($binary);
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

        $hostBinary = @\inet_pton($host);

        if ($hostBinary === false || \strlen($hostBinary) !== 4) {
            return null;
        }

        return self::binaryToString($hostBinary);
    }

    private static function isValidPort(string $value): bool
    {
        if ($value === '' || \strlen($value) > 5 || !\ctype_digit($value)) {
            return false;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535;
    }

    private static function binaryToString(string $binary): ?string
    {
        if (\strlen($binary) === 16) {
            $mapped = self::mappedIpv4($binary);

            if ($mapped !== null) {
                $binary = $mapped;
            }
        }

        $normalized = \inet_ntop($binary);

        return $normalized === false ? null : $normalized;
    }

    private static function toBinary(string $ip): ?string
    {
        $binary = @\inet_pton(\trim($ip));

        if ($binary === false) {
            return null;
        }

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
