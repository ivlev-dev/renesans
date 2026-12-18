<?php

declare(strict_types=1);

namespace Renesans\Encryption;

final readonly class EnvSecrets implements SecretsInterface
{
    public function __construct(private string $prefix = '')
    {
    }

    public function get(string $name, ?string $default = null): ?string
    {
        $key = $this->prefix . $name;

        $value = getenv($key);
        if (is_string($value)) {
            return $value;
        }

        if (array_key_exists($key, $_ENV) && is_string($_ENV[$key])) {
            return $_ENV[$key];
        }

        return $default;
    }

    public function has(string $name): bool
    {
        $key = $this->prefix . $name;

        if (is_string(getenv($key))) {
            return true;
        }

        return array_key_exists($key, $_ENV) && is_string($_ENV[$key]);
    }
}
