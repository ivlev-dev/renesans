<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

final class AccessToken
{
    private bool $revoked;

    public function __construct(
        public readonly string $tokenHash,
        public readonly string $clientId,
        public readonly ?string $userId,
        public readonly ScopeSet $scopes,
        public readonly int $expiresAt,
        public readonly int $createdAt,
        public readonly string $tokenType = 'Bearer',
        public readonly ?string $jti = null,
        public readonly ?string $familyId = null,
        bool $revoked = false,
        public readonly ?string $dpopJkt = null,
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

    public function subject(): string
    {
        return $this->userId ?? $this->clientId;
    }

    public function isDpopBound(): bool
    {
        return $this->dpopJkt !== null && $this->dpopJkt !== '';
    }
}
