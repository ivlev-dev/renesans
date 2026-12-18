<?php

declare(strict_types=1);

namespace Renesans\Security;

use Renesans\Security\Internal\IpAddress;

final readonly class TrustedProxy
{
    private string $binary;

    private string $mask;

    public function __construct(
        public string $address,
        public int $prefixLength,
        public int $family,
        public bool $isCidr,
        string $binary,
    ) {
        $mask = self::maskFor($prefixLength, strlen($binary));
        $this->mask = $mask;
        $this->binary = $binary & $mask;
    }

    public static function fromString(string $cidr): self
    {
        $cidr = trim($cidr);

        if ($cidr === '' || strpbrk($cidr, " \t\r\n\0;,[]%") !== false) {
            throw new InvalidProxyException('Invalid trusted proxy address.');
        }

        $slash = strpos($cidr, '/');
        $hasPrefix = $slash !== false;
        $prefix = null;

        if ($hasPrefix) {
            if (strpos($cidr, '/', $slash + 1) !== false) {
                throw new InvalidProxyException('Invalid trusted proxy CIDR notation.');
            }

            $address = trim(substr($cidr, 0, $slash));
            $prefixValue = trim(substr($cidr, $slash + 1));

            if ($prefixValue === '' || strlen($prefixValue) > 3 || !ctype_digit($prefixValue)) {
                throw new InvalidProxyException('Invalid trusted proxy CIDR prefix.');
            }

            $prefix = (int) $prefixValue;
        } else {
            $address = trim($cidr);
        }

        $binary = @inet_pton($address);

        if ($binary === false) {
            throw new InvalidProxyException('Invalid trusted proxy address.');
        }

        if (strlen($binary) === 4) {
            $prefixLength = $prefix ?? 32;

            if ($prefixLength > 32) {
                throw new InvalidProxyException('IPv4 CIDR prefix must be between 0 and 32.');
            }

            return self::create($binary, $prefixLength, 4, $hasPrefix);
        }

        $mapped = IpAddress::mappedToIpv4($binary);

        if ($mapped !== null) {
            if (!$hasPrefix) {
                return self::create($mapped, 32, 4, false);
            }

            if ($prefix >= 96) {
                return self::create($mapped, $prefix - 96, 4, true);
            }
        }

        $prefixLength = $prefix ?? 128;

        if ($prefixLength > 128) {
            throw new InvalidProxyException('IPv6 CIDR prefix must be between 0 and 128.');
        }

        return self::create($binary, $prefixLength, 6, $hasPrefix);
    }

    public function contains(string $ip): bool
    {
        $binary = IpAddress::toBinary($ip);

        if ($binary === null) {
            return false;
        }

        return $this->containsBinary($binary);
    }

    public function containsBinary(string $binary): bool
    {
        if (strlen($binary) !== strlen($this->binary)) {
            return false;
        }

        return ($binary & $this->mask) === $this->binary;
    }

    public function __toString(): string
    {
        return $this->address . '/' . $this->prefixLength;
    }

    private static function create(string $binary, int $prefixLength, int $family, bool $isCidr): self
    {
        $mask = self::maskFor($prefixLength, strlen($binary));
        $masked = $binary & $mask;
        $address = inet_ntop($masked);

        if ($address === false) {
            throw new InvalidProxyException('Unable to normalize trusted proxy address.');
        }

        return new self($address, $prefixLength, $family, $isCidr, $masked);
    }

    private static function maskFor(int $prefixLength, int $length): string
    {
        $fullBytes = intdiv($prefixLength, 8);

        if ($fullBytes >= $length) {
            return str_repeat("\xff", $length);
        }

        $mask = str_repeat("\xff", $fullBytes);
        $remainingBits = $prefixLength % 8;

        if ($remainingBits > 0) {
            $mask .= chr((0xFF << (8 - $remainingBits)) & 0xFF);
        }

        $missing = $length - strlen($mask);

        if ($missing > 0) {
            $mask .= str_repeat("\x00", $missing);
        }

        return $mask;
    }
}
