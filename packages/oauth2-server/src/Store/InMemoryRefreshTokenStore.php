<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Closure;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Security\TokenGenerator;

final class InMemoryRefreshTokenStore implements RefreshTokenStoreInterface
{
    /**
     * @var array<string, RefreshToken>
     */
    private array $tokens = [];

    /**
     * @var array<string, array<string, true>>
     */
    private array $familyIndex = [];

    /**
     * @var array<string, true>
     */
    private array $revokedFamilies = [];

    private ?int $minExpiresAt = null;

    public function __construct(
        private readonly ?Closure $clock = null,
    ) {
    }

    public function save(RefreshToken $token): void
    {
        if (isset($this->revokedFamilies[$token->familyId])) {
            throw new FamilyRevokedException('Refresh token family has been revoked');
        }

        $this->purge();

        $existing = $this->tokens[$token->tokenHash] ?? null;

        if ($existing !== null && $existing->familyId !== $token->familyId) {
            $this->removeFromFamilyIndex($existing->familyId, $token->tokenHash);
        }

        $this->tokens[$token->tokenHash] = $token;
        $this->familyIndex[$token->familyId][$token->tokenHash] = true;

        if ($this->minExpiresAt === null || $token->expiresAt < $this->minExpiresAt) {
            $this->minExpiresAt = $token->expiresAt;
        }
    }

    public function findByHash(string $tokenHash): ?RefreshToken
    {
        $this->purge();
        $token = $this->tokens[$tokenHash] ?? null;

        if ($token === null) {
            return null;
        }

        if ($token->isExpired($this->now())) {
            $this->remove($tokenHash, $token);

            return null;
        }

        if (isset($this->revokedFamilies[$token->familyId])) {
            $token->revoke();
        }

        return $token;
    }

    public function findByToken(string $token): ?RefreshToken
    {
        return $this->findByHash(TokenGenerator::hash($token));
    }

    public function consumeByHash(string $tokenHash): ?RefreshToken
    {
        $token = $this->findByHash($tokenHash);

        if ($token === null || $token->isRevoked()) {
            return null;
        }

        $token->revoke();

        return $token;
    }

    public function revokeByHash(string $tokenHash): void
    {
        $token = $this->tokens[$tokenHash] ?? null;

        if ($token !== null) {
            $token->revoke();
        }
    }

    public function revokeByToken(string $token): void
    {
        $this->revokeByHash(TokenGenerator::hash($token));
    }

    public function revokeFamily(string $familyId): void
    {
        if ($familyId === '') {
            return;
        }

        $this->revokedFamilies[$familyId] = true;
        $hashes = $this->familyIndex[$familyId] ?? null;

        if ($hashes === null) {
            return;
        }

        foreach ($hashes as $hash => $_) {
            $token = $this->tokens[$hash] ?? null;

            if ($token !== null && $token->familyId === $familyId) {
                $token->revoke();
            }
        }
    }

    public function deleteByHash(string $tokenHash): void
    {
        $token = $this->tokens[$tokenHash] ?? null;

        if ($token !== null) {
            $this->remove($tokenHash, $token);

            return;
        }

        unset($this->tokens[$tokenHash]);
    }

    public function purge(): void
    {
        if ($this->tokens === []) {
            return;
        }

        $now = $this->now();

        if ($this->minExpiresAt !== null && $now < $this->minExpiresAt) {
            return;
        }

        $minExpiresAt = null;

        foreach ($this->tokens as $hash => $token) {
            if ($token->isExpired($now)) {
                $this->remove($hash, $token);

                continue;
            }

            if ($minExpiresAt === null || $token->expiresAt < $minExpiresAt) {
                $minExpiresAt = $token->expiresAt;
            }
        }

        $this->minExpiresAt = $minExpiresAt;
    }

    public function count(): int
    {
        $this->purge();

        return count($this->tokens);
    }

    private function remove(string $tokenHash, RefreshToken $token): void
    {
        unset($this->tokens[$tokenHash]);
        $this->removeFromFamilyIndex($token->familyId, $tokenHash);

        if ($this->minExpiresAt !== null && $token->expiresAt <= $this->minExpiresAt) {
            $this->minExpiresAt = null;
        }
    }

    private function removeFromFamilyIndex(?string $familyId, string $tokenHash): void
    {
        if ($familyId === null) {
            return;
        }

        unset($this->familyIndex[$familyId][$tokenHash]);

        if (isset($this->familyIndex[$familyId]) && $this->familyIndex[$familyId] === []) {
            unset($this->familyIndex[$familyId]);
        }
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
