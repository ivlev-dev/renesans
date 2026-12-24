<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests\Support;

use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface;

use function Renesans\Coroutine\delay;

final class DelayedRefreshTokenStore implements RefreshTokenStoreInterface
{
    public function __construct(
        private readonly RefreshTokenStoreInterface $inner,
        private readonly bool $delayAfterConsume = false,
    ) {
    }

    public function save(RefreshToken $token): void
    {
        $this->inner->save($token);
    }

    public function findByHash(string $tokenHash): ?RefreshToken
    {
        return $this->inner->findByHash($tokenHash);
    }

    public function findByToken(string $token): ?RefreshToken
    {
        $found = $this->inner->findByToken($token);
        delay(0);

        if ($found === null) {
            return null;
        }

        return clone $found;
    }

    public function consumeByHash(string $tokenHash): ?RefreshToken
    {
        $consumed = $this->inner->consumeByHash($tokenHash);

        if ($consumed !== null && $this->delayAfterConsume) {
            delay(0);
        }

        return $consumed;
    }

    public function revokeByHash(string $tokenHash): void
    {
        $this->inner->revokeByHash($tokenHash);
    }

    public function revokeByToken(string $token): void
    {
        $this->inner->revokeByToken($token);
    }

    public function revokeFamily(string $familyId): void
    {
        $this->inner->revokeFamily($familyId);
    }

    public function deleteByHash(string $tokenHash): void
    {
        $this->inner->deleteByHash($tokenHash);
    }

    public function purge(): void
    {
        $this->inner->purge();
    }

    public function count(): int
    {
        return $this->inner->count();
    }
}
