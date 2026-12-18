<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

final class AuthorizationCode
{
    private bool $used;

    public function __construct(
        public readonly string $codeHash,
        public readonly string $clientId,
        public readonly string $userId,
        public readonly string $redirectUri,
        public readonly ScopeSet $scopes,
        public readonly int $expiresAt,
        public readonly ?string $codeChallenge = null,
        public readonly ?string $codeChallengeMethod = null,
        public readonly ?string $nonce = null,
        public readonly ?int $authTime = null,
        public readonly int $createdAt = 0,
        bool $used = false,
        public readonly ?string $dpopJkt = null,
    ) {
        $this->used = $used;
    }

    public function isUsed(): bool
    {
        return $this->used;
    }

    public function markUsed(): void
    {
        $this->used = true;
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function requiresPkce(): bool
    {
        return $this->codeChallenge !== null;
    }
}
