<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

interface DiscoveryCacheInterface
{
    public function get(string $issuer, ?int $now = null): ?ProviderMetadata;

    public function set(string $issuer, ProviderMetadata $metadata, ?int $expiresAt = null): void;

    public function delete(string $issuer): void;
}
