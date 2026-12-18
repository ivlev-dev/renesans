<?php

declare(strict_types=1);

namespace Renesans\Encryption;

interface SecretsInterface
{
    public function get(string $name, ?string $default = null): ?string;

    public function has(string $name): bool;
}
