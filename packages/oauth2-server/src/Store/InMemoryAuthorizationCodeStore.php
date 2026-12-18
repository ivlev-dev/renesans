<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Closure;
use Renesans\OAuth2\Server\Model\AuthorizationCode;

final class InMemoryAuthorizationCodeStore implements AuthorizationCodeStoreInterface
{
    /**
     * @var array<string, AuthorizationCode>
     */
    private array $codes = [];

    private ?int $minExpiresAt = null;

    public function __construct(
        private readonly ?Closure $clock = null,
    ) {
    }

    public function save(AuthorizationCode $code): void
    {
        $this->purge();
        $this->codes[$code->codeHash] = $code;

        if ($this->minExpiresAt === null || $code->expiresAt < $this->minExpiresAt) {
            $this->minExpiresAt = $code->expiresAt;
        }
    }

    public function find(string $codeHash): ?AuthorizationCode
    {
        $this->purge();
        $code = $this->codes[$codeHash] ?? null;

        if ($code === null) {
            return null;
        }

        if ($code->isExpired($this->now())) {
            $this->remove($codeHash, $code);

            return null;
        }

        return $code;
    }

    public function consume(string $codeHash): ?AuthorizationCode
    {
        $code = $this->find($codeHash);

        if ($code === null || $code->isUsed()) {
            return null;
        }

        $code->markUsed();

        return $code;
    }

    public function delete(string $codeHash): void
    {
        $code = $this->codes[$codeHash] ?? null;

        if ($code !== null) {
            $this->remove($codeHash, $code);

            return;
        }

        unset($this->codes[$codeHash]);
    }

    public function purge(): void
    {
        if ($this->codes === []) {
            return;
        }

        $now = $this->now();

        if ($this->minExpiresAt !== null && $now < $this->minExpiresAt) {
            return;
        }

        $minExpiresAt = null;

        foreach ($this->codes as $hash => $code) {
            if ($code->isExpired($now)) {
                $this->remove($hash, $code);

                continue;
            }

            if ($minExpiresAt === null || $code->expiresAt < $minExpiresAt) {
                $minExpiresAt = $code->expiresAt;
            }
        }

        $this->minExpiresAt = $minExpiresAt;
    }

    public function count(): int
    {
        $this->purge();

        return count($this->codes);
    }

    private function remove(string $codeHash, AuthorizationCode $code): void
    {
        unset($this->codes[$codeHash]);

        if ($this->minExpiresAt !== null && $code->expiresAt <= $this->minExpiresAt) {
            $this->minExpiresAt = null;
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
