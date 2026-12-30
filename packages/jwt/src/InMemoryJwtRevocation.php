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

    /**
     * @var \SplPriorityQueue<int, mixed>|null
     */
    private ?\SplPriorityQueue $expiryQueue = null;

    public function __construct(
        private readonly ?Closure $clock = null,
        private readonly int $defaultTtl = 3600,
    ) {
    }

    public function isRevoked(Jwt $jwt): bool
    {
        $identifier = $this->identifier($jwt);

        if ($identifier === null) {
            return false;
        }

        $now = $this->now();
        $this->prune($now);

        if (!isset($this->revoked[$identifier])) {
            return false;
        }

        if ($this->revoked[$identifier] <= $now) {
            unset($this->revoked[$identifier]);

            return false;
        }

        return true;
    }

    public function revoke(Jwt $jwt, ?int $ttl = null): void
    {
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
        $this->queueExpiry($identifier, $expiresAt);
    }

    public function purge(): void
    {
        $this->prune($this->now());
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
            $audience = $jwt->getAudience();
            sort($audience, SORT_STRING);

            return 'jti:' . hash('sha256', ($jwt->getIssuer() ?? '') . "\0" . implode("\0", $audience) . "\0" . $jti);
        }

        $raw = $jwt->raw();

        if ($raw !== null && $raw !== '') {
            return 'token:' . hash('sha256', $raw);
        }

        return null;
    }

    private function queueExpiry(string $identifier, int $expiresAt): void
    {
        if ($this->expiryQueue === null) {
            $this->expiryQueue = new \SplPriorityQueue();
        }

        $this->expiryQueue->insert([$expiresAt, $identifier], PHP_INT_MAX - $expiresAt);
    }

    private function prune(int $now): void
    {
        if ($this->expiryQueue === null) {
            return;
        }

        while (!$this->expiryQueue->isEmpty()) {
            $top = $this->expiryQueue->top();

            if (!is_array($top) || !isset($top[0], $top[1]) || !is_int($top[0]) || !is_string($top[1])) {
                $this->expiryQueue->extract();

                continue;
            }

            if ($top[0] > $now) {
                return;
            }

            $this->expiryQueue->extract();

            if (($this->revoked[$top[1]] ?? null) === $top[0]) {
                unset($this->revoked[$top[1]]);
            }
        }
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
