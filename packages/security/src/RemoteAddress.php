<?php

declare(strict_types=1);

namespace Renesans\Security;

use Stringable;
use Renesans\Security\Internal\IpAddress;

final readonly class RemoteAddress implements Stringable
{
    public ?string $ip;

    public function __construct(?string $value)
    {
        if ($value === null || trim($value) === '') {
            $this->ip = null;
            return;
        }

        $this->ip = IpAddress::normalize($value);
    }

    /**
     * @param array<array-key, mixed> $serverParams
     */
    public static function fromServerParams(array $serverParams): self
    {
        $value = $serverParams['REMOTE_ADDR'] ?? null;

        return new self(is_string($value) ? $value : null);
    }

    public static function fromString(?string $value): self
    {
        return new self($value);
    }

    public function isValid(): bool
    {
        return $this->ip !== null;
    }

    public function value(string $unknown = 'unknown'): string
    {
        return $this->ip ?? $unknown;
    }

    public function __toString(): string
    {
        return $this->value();
    }
}
