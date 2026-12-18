<?php

declare(strict_types=1);

namespace Renesans\Observability\AccessLog;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

final class ClientIpResolver
{
    /**
     * @var list<array{network: string, bits: int, length: int, fullBytes: int, remainder: int, mask: int}>
     */
    private readonly array $trusted;

    /**
     * @var array<string, string|false>
     */
    private array $packed = [];

    /**
     * @param array<array-key, mixed> $trustedProxies
     */
    public function __construct(array $trustedProxies = [])
    {
        $trusted = [];

        foreach ($trustedProxies as $proxy) {
            if (!is_string($proxy) || trim($proxy) === '') {
                throw new InvalidArgumentException('Trusted proxy must be a non-empty IP address or CIDR range');
            }

            $trusted[] = self::parseCidr(trim($proxy));
        }

        $this->trusted = $trusted;
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $remote = self::remoteAddress($request);

        if ($remote === '' || $this->trusted === [] || !$this->isTrusted($remote)) {
            return $remote;
        }

        $forwarded = $request->getHeaderLine('X-Forwarded-For');

        if ($forwarded === '') {
            return $remote;
        }

        $first = null;
        $selected = null;

        foreach (explode(',', $forwarded) as $part) {
            $candidate = trim($part);

            if ($candidate === '' || filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                continue;
            }

            if ($first === null) {
                $first = $candidate;
            }

            if (!$this->isTrusted($candidate)) {
                $selected = $candidate;
            }
        }

        return $selected ?? $first ?? $remote;
    }

    public static function remoteAddress(ServerRequestInterface $request): string
    {
        $params = $request->getServerParams();
        $remote = $params['REMOTE_ADDR'] ?? null;

        return is_string($remote) ? trim($remote) : '';
    }

    private function isTrusted(string $ip): bool
    {
        $binary = $this->pack($ip);

        if ($binary === false) {
            return false;
        }

        $length = strlen($binary);

        foreach ($this->trusted as $entry) {
            if ($entry['length'] !== $length) {
                continue;
            }

            if ($entry['bits'] === 0) {
                return true;
            }

            $fullBytes = $entry['fullBytes'];

            if ($fullBytes > 0 && strncmp($binary, $entry['network'], $fullBytes) !== 0) {
                continue;
            }

            $remainder = $entry['remainder'];

            if ($remainder !== 0) {
                $mask = $entry['mask'];

                if ((ord($binary[$fullBytes]) & $mask) !== (ord($entry['network'][$fullBytes]) & $mask)) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }

    private function pack(string $ip): string|false
    {
        if (array_key_exists($ip, $this->packed)) {
            return $this->packed[$ip];
        }

        if (count($this->packed) >= 512) {
            $this->packed = [];
        }

        $binary = @inet_pton($ip);
        $this->packed[$ip] = $binary;

        return $binary;
    }

    /**
     * @return array{network: string, bits: int, length: int, fullBytes: int, remainder: int, mask: int}
     */
    private static function parseCidr(string $proxy): array
    {
        $parts = explode('/', $proxy);

        if (count($parts) > 2) {
            throw new InvalidArgumentException("Invalid trusted proxy CIDR: '$proxy'");
        }

        $ip = $parts[0];
        $binary = @inet_pton($ip);

        if ($binary === false) {
            throw new InvalidArgumentException("Invalid trusted proxy IP address: '$proxy'");
        }

        $length = strlen($binary);
        $maxBits = $length * 8;

        if (count($parts) === 1) {
            $bits = $maxBits;
        } else {
            $prefix = $parts[1];

            if ($prefix === '' || !ctype_digit($prefix)) {
                throw new InvalidArgumentException("Invalid trusted proxy CIDR prefix: '$proxy'");
            }

            $bits = (int) $prefix;

            if ($bits < 0 || $bits > $maxBits) {
                throw new InvalidArgumentException("Invalid trusted proxy CIDR prefix: '$proxy'");
            }
        }

        $remainder = $bits % 8;
        $mask = $remainder === 0 ? 0 : (0xFF << (8 - $remainder)) & 0xFF;

        return [
            'network' => $binary,
            'bits' => $bits,
            'length' => $length,
            'fullBytes' => intdiv($bits, 8),
            'remainder' => $remainder,
            'mask' => $mask,
        ];
    }
}
