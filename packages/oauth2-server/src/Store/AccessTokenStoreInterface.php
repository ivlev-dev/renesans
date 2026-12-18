<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Renesans\OAuth2\Server\Model\AccessToken;

interface AccessTokenStoreInterface
{
    public function save(AccessToken $token): void;

    public function findByHash(string $tokenHash): ?AccessToken;

    public function findByToken(string $token): ?AccessToken;

    public function revokeByHash(string $tokenHash): void;

    public function revokeByToken(string $token): void;

    public function revokeFamily(string $familyId): void;

    public function deleteByHash(string $tokenHash): void;

    public function purge(): void;

    public function count(): int;
}
