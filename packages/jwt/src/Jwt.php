<?php

declare(strict_types=1);

namespace Renesans\Jwt;

final readonly class Jwt
{
    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $claims
     */
    public function __construct(
        private array $header,
        private array $claims,
        private string $signature,
        private ?string $raw = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getHeader(): array
    {
        return $this->header;
    }

    /**
     * @return array<string, mixed>
     */
    public function getClaims(): array
    {
        return $this->claims;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->claims;
    }

    public function getClaim(string $name, mixed $default = null): mixed
    {
        if (!array_key_exists($name, $this->claims)) {
            return $default;
        }

        return $this->claims[$name];
    }

    public function hasClaim(string $name): bool
    {
        return array_key_exists($name, $this->claims);
    }

    public function getSubject(): ?string
    {
        $value = $this->getClaim('sub');

        return is_string($value) ? $value : null;
    }

    public function getIssuer(): ?string
    {
        $value = $this->getClaim('iss');

        return is_string($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    public function getAudience(): array
    {
        $value = $this->getClaim('aud');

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
        $value = $this->getClaim('exp');

        return is_int($value) ? $value : null;
    }

    public function getNotBefore(): ?int
    {
        $value = $this->getClaim('nbf');

        return is_int($value) ? $value : null;
    }

    public function getIssuedAt(): ?int
    {
        $value = $this->getClaim('iat');

        return is_int($value) ? $value : null;
    }

    public function getId(): ?string
    {
        $value = $this->getClaim('jti');

        return is_string($value) ? $value : null;
    }

    public function getAlgorithm(): ?Algorithm
    {
        $value = $this->header['alg'] ?? null;

        return is_string($value) ? Algorithm::tryFrom($value) : null;
    }

    public function getKeyId(): ?string
    {
        $value = $this->header['kid'] ?? null;

        return is_string($value) ? $value : null;
    }

    public function getSignature(): string
    {
        return $this->signature;
    }

    public function raw(): ?string
    {
        return $this->raw;
    }

    public function getToken(): ?string
    {
        return $this->raw;
    }
}
