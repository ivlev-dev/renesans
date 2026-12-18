<?php

declare(strict_types=1);

namespace Renesans\Jwt;

use Closure;
use Renesans\Jwt\Exception\InvalidTokenException;

final class InMemoryJwtRevocation implements JwtRevocationInterface
{
    /**
     * @var array<string, int>
     */
    private array $revoked = [];

    public function __construct(
        private readonly ?Closure $clock = null,
        private readonly int $defaultTtl = 3600,
    ) {
    }

    public function isRevoked(Jwt $jwt): bool
    {
        $this->purge();
        $identifier = $this->identifier($jwt);

        if ($identifier === null || !isset($this->revoked[$identifier])) {
            return false;
        }

        if ($this->revoked[$identifier] <= $this->now()) {
            unset($this->revoked[$identifier]);

            return false;
        }

        return true;
    }

    public function revoke(Jwt $jwt, ?int $ttl = null): void
    {
        $this->purge();
        $identifier = $this->identifier($jwt);

        if ($identifier === null) {
            throw new InvalidTokenException('Token has neither jti nor raw representation');
        }

        $now = $this->now();

        if ($ttl !== null) {
            $expiresAt = $now + $ttl;
        } else {
            $expiresAt = $jwt->getExpiration() ?? $now + $this->defaultTtl;
        }

        if ($expiresAt <= $now) {
            unset($this->revoked[$identifier]);

            return;
        }

        $this->revoked[$identifier] = $expiresAt;
    }

    public function purge(): void
    {
        if ($this->revoked === []) {
            return;
        }

        $now = $this->now();

        foreach ($this->revoked as $identifier => $expiresAt) {
            if ($expiresAt <= $now) {
                unset($this->revoked[$identifier]);
            }
        }
    }

    public function count(): int
    {
        $this->purge();

        return count($this->revoked);
    }

    private function identifier(Jwt $jwt): ?string
    {
        $jti = $jwt->getId();

        if ($jti !== null && $jti !== '') {
            return 'jti:' . $jti;
        }

        $raw = $jwt->raw();

        if ($raw !== null && $raw !== '') {
            return 'token:' . hash('sha256', $raw);
        }

        return null;
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        $now = ($this->clock)();

        return is_int($now) ? $now : 0;
    }
}
