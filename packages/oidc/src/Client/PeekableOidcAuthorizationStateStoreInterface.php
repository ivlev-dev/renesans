<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

interface PeekableOidcAuthorizationStateStoreInterface extends OidcAuthorizationStateStoreInterface
{
    public function peek(string $state, ?int $now = null): ?OidcAuthorizationState;
}
