<?php

declare(strict_types=1);

namespace Renesans\Http\Cache;

final class CacheEntry
{
    /**
     * @param list<string> $varyNames
     * @param array<string, string> $varyValues
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public readonly string $baseKey,
        public readonly string $method,
        public readonly string $scheme,
        public readonly string $authority,
        public readonly string $path,
        public readonly string $target,
        public readonly array $varyNames,
        public readonly array $varyValues,
        public readonly int $status,
        public readonly string $reasonPhrase,
        public readonly string $protocolVersion,
        public readonly array $headers,
        public readonly string $body,
        public readonly float $storedAt,
        public readonly float $expiresAt,
    ) {
    }

    /**
     * @param callable(string): string $requestValueResolver
     */
    public function matches(callable $requestValueResolver): bool
    {
        foreach ($this->varyNames as $name) {
            $expected = $this->varyValues[$name] ?? '';

            if ($requestValueResolver($name) !== $expected) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $varyNames
     * @param array<string, string> $varyValues
     */
    public function hasSameVary(array $varyNames, array $varyValues): bool
    {
        if ($this->varyNames !== $varyNames) {
            return false;
        }

        foreach ($varyNames as $name) {
            if (($this->varyValues[$name] ?? '') !== ($varyValues[$name] ?? '')) {
                return false;
            }
        }

        return true;
    }
}
