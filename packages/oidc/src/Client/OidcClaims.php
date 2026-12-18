<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use ArrayAccess;

/**
 * @implements ArrayAccess<string, mixed>
 */
final readonly class OidcClaims implements ArrayAccess
{
    /**
     * @param array<string, mixed> $claims
     */
    public function __construct(
        private array $claims,
    ) {
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->claims) ? $this->claims[$name] : $default;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->claims);
    }

    public function getString(string $name, ?string $default = null): ?string
    {
        $value = $this->claims[$name] ?? null;

        return is_string($value) ? $value : $default;
    }

    public function getInt(string $name, ?int $default = null): ?int
    {
        $value = $this->claims[$name] ?? null;

        return is_int($value) ? $value : $default;
    }

    public function getSubject(): ?string
    {
        return $this->getString('sub');
    }

    public function getIssuer(): ?string
    {
        return $this->getString('iss');
    }

    /**
     * @return list<string>
     */
    public function getAudience(): array
    {
        $value = $this->claims['aud'] ?? null;

        if (is_string($value)) {
            return [$value];
        }

        if (!is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $item) {
            if (is_string($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    public function getExpiration(): ?int
    {
        return $this->getInt('exp');
    }

    public function getIssuedAt(): ?int
    {
        return $this->getInt('iat');
    }

    public function getNonce(): ?string
    {
        return $this->getString('nonce');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->claims;
    }

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->claims);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->claims[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('OidcClaims is immutable');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('OidcClaims is immutable');
    }
}
