<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Dpop;

use Closure;
use InvalidArgumentException;

final class InMemoryDpopReplayStore implements DpopReplayStoreInterface
{
    /**
     * @var array<string, int>
     */
    private array $entries = [];

    private ?int $minExpiresAt = null;

    public function __construct(
        private readonly ?Closure $clock = null,
    ) {
    }

    public function consume(string $jti, int $expiresAt): bool
    {
        if ($jti === '') {
            throw new InvalidArgumentException('DPoP jti must not be empty');
        }

        $now = $this->now();
        $this->purge($now);

        if ($expiresAt <= $now) {
            return false;
        }

        if (isset($this->entries[$jti])) {
            return false;
        }

        $this->entries[$jti] = $expiresAt;

        if ($this->minExpiresAt === null || $expiresAt < $this->minExpiresAt) {
            $this->minExpiresAt = $expiresAt;
        }

        return true;
    }

    public function purge(?int $now = null): void
    {
        if ($this->entries === []) {
            $this->minExpiresAt = null;

            return;
        }

        $current = $now ?? $this->now();

        if ($this->minExpiresAt !== null && $current < $this->minExpiresAt) {
            return;
        }

        $minExpiresAt = null;

        foreach ($this->entries as $jti => $expiresAt) {
            if ($expiresAt <= $current) {
                unset($this->entries[$jti]);

                continue;
            }

            if ($minExpiresAt === null || $expiresAt < $minExpiresAt) {
                $minExpiresAt = $expiresAt;
            }
        }

        $this->minExpiresAt = $minExpiresAt;
    }

    public function count(?int $now = null): int
    {
        $this->purge($now);

        return count($this->entries);
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
