<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Renesans\Jwt\Key\KeySet;

interface JwksCacheInterface
{
    public function get(string $jwksUri, ?int $now = null): ?KeySet;

    public function set(string $jwksUri, KeySet $keys, ?int $expiresAt = null): void;

    public function delete(string $jwksUri): void;

    public function clear(): void;
}
