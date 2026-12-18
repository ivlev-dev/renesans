<?php

declare(strict_types=1);

namespace Renesans\Encryption;

final readonly class ArraySecrets implements SecretsInterface
{
    /**
     * @param array<string, string> $values
     */
    public function __construct(private array $values = [])
    {
    }

    public function get(string $name, ?string $default = null): ?string
    {
        return $this->values[$name] ?? $default;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }
}
