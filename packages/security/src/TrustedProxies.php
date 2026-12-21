<?php

declare(strict_types=1);

namespace Renesans\Security;

use Renesans\Security\Internal\IpAddress;

final class TrustedProxies
{
    private const int CACHE_LIMIT = 512;

    /**
     * @var list<TrustedProxy>
     */
    private readonly array $trusted;

    /**
     * @var list<TrustedProxy>
     */
    private readonly array $excluded;

    /**
     * @var list<TrustedProxy>
     */
    private readonly array $trustedV4;

    /**
     * @var list<TrustedProxy>
     */
    private readonly array $trustedV6;

    /**
     * @var list<TrustedProxy>
     */
    private readonly array $excludedV4;

    /**
     * @var list<TrustedProxy>
     */
    private readonly array $excludedV6;

    /**
     * @var array<string, bool>
     */
    private array $cache = [];

    /**
     * @param array<array-key, mixed> $proxies
     * @param array<array-key, mixed> $excluded
     */
    public function __construct(array $proxies = [], array $excluded = [])
    {
        $this->trusted = self::normalizeList($proxies);
        $this->excluded = self::normalizeList($excluded);
        $this->trustedV4 = self::filterFamily($this->trusted, 4);
        $this->trustedV6 = self::filterFamily($this->trusted, 6);
        $this->excludedV4 = self::filterFamily($this->excluded, 4);
        $this->excludedV6 = self::filterFamily($this->excluded, 6);
    }

    public function isTrusted(string $ip): bool
    {
        if ($this->trusted === []) {
            return false;
        }

        if (isset($this->cache[$ip])) {
            return $this->cache[$ip];
        }

        $binary = IpAddress::toBinary($ip);

        if ($binary === null) {
            return $this->remember($ip, false);
        }

        $isV4 = strlen($binary) === 4;
        $excludedList = $isV4 ? $this->excludedV4 : $this->excludedV6;

        foreach ($excludedList as $excluded) {
            if ($excluded->containsBinary($binary)) {
                return $this->remember($ip, false);
            }
        }

        $trustedList = $isV4 ? $this->trustedV4 : $this->trustedV6;

        foreach ($trustedList as $proxy) {
            if ($proxy->containsBinary($binary)) {
                return $this->remember($ip, true);
            }
        }

        return $this->remember($ip, false);
    }

    public function isEmpty(): bool
    {
        return $this->trusted === [];
    }

    /**
     * @return list<TrustedProxy>
     */
    public function all(): array
    {
        return $this->trusted;
    }

    /**
     * @return list<TrustedProxy>
     */
    public function excluded(): array
    {
        return $this->excluded;
    }

    private function remember(string $ip, bool $trusted): bool
    {
        if (strlen($ip) <= 64) {
            if (count($this->cache) >= self::CACHE_LIMIT) {
                unset($this->cache[array_key_first($this->cache)]);
            }
            $this->cache[$ip] = $trusted;
        }

        return $trusted;
    }

    /**
     * @param list<TrustedProxy> $proxies
     * @return list<TrustedProxy>
     */
    private static function filterFamily(array $proxies, int $family): array
    {
        $result = [];

        foreach ($proxies as $proxy) {
            if ($proxy->family === $family) {
                $result[] = $proxy;
            }
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $items
     * @return list<TrustedProxy>
     */
    private static function normalizeList(array $items): array
    {
        $result = [];

        foreach ($items as $item) {
            if ($item instanceof TrustedProxy) {
                $result[] = $item;
                continue;
            }

            if (!is_string($item) || trim($item) === '') {
                throw new InvalidProxyException('Trusted proxy entry must be a non-empty string or TrustedProxy.');
            }

            $result[] = TrustedProxy::fromString($item);
        }

        return $result;
    }
}
