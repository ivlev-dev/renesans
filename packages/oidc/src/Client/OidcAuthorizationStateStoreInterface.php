<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

interface OidcAuthorizationStateStoreInterface
{
    public function save(OidcAuthorizationState $state): void;

    public function consume(string $state, ?int $now = null): ?OidcAuthorizationState;

    public function cleanup(?int $now = null): int;
}
