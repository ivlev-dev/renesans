<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

interface PeekableAuthorizationStateStoreInterface extends AuthorizationStateStoreInterface
{
    public function peek(string $state, ?int $now = null): ?AuthorizationState;
}
