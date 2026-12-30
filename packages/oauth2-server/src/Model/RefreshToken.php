<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

final class RefreshToken
{
    private bool $revoked;

    public function __construct(
        public readonly string $tokenHash,
        public readonly string $clientId,
        public readonly ?string $userId,
        public readonly ScopeSet $scopes,
        public readonly int $expiresAt,
        public readonly int $createdAt,
        public readonly string $familyId,
        public readonly ?string $parentTokenHash = null,
        bool $revoked = false,
        public readonly ?string $dpopJkt = null,
        public readonly ?int $authTime = null,
    ) {
        $this->revoked = $revoked;
    }

    public function isRevoked(): bool
    {
        return $this->revoked;
    }

    public function revoke(): void
    {
        $this->revoked = true;
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function isUsable(int $now): bool
    {
        return !$this->revoked && !$this->isExpired($now);
    }

    public function isDpopBound(): bool
    {
        return $this->dpopJkt !== null && $this->dpopJkt !== '';
    }
}
