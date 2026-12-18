<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

interface AuthorizationStateStoreInterface
{
    public function save(AuthorizationState $state): void;

    public function consume(string $state, ?int $now = null): ?AuthorizationState;

    public function cleanup(?int $now = null): int;
}
