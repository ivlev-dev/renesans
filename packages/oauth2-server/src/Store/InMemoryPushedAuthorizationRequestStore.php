<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Closure;
use Renesans\OAuth2\Server\Model\PushedAuthorizationRequest;
use Renesans\OAuth2\Server\Security\TokenGenerator;

final class InMemoryPushedAuthorizationRequestStore implements PushedAuthorizationRequestStoreInterface
{
    /**
     * @var array<string, PushedAuthorizationRequest>
     */
    private array $requests = [];

    private ?int $minExpiresAt = null;

    public function __construct(
        private readonly ?Closure $clock = null,
    ) {
    }

    public function save(PushedAuthorizationRequest $request): void
    {
        $this->purge();
        $this->requests[TokenGenerator::hash($request->requestUri)] = $request;

        if ($this->minExpiresAt === null || $request->expiresAt < $this->minExpiresAt) {
            $this->minExpiresAt = $request->expiresAt;
        }
    }

    public function find(string $requestUri): ?PushedAuthorizationRequest
    {
        if ($requestUri === '') {
            return null;
        }

        $this->purge();
        $hash = TokenGenerator::hash($requestUri);
        $request = $this->requests[$hash] ?? null;

        if ($request === null) {
            return null;
        }

        if ($request->isExpired($this->now())) {
            unset($this->requests[$hash]);

            if ($this->minExpiresAt !== null && $request->expiresAt <= $this->minExpiresAt) {
                $this->minExpiresAt = null;
            }

            return null;
        }

        return $request;
    }

    public function consume(string $requestUri): ?PushedAuthorizationRequest
    {
        if ($requestUri === '') {
            return null;
        }

        $this->purge();
        $hash = TokenGenerator::hash($requestUri);
        $request = $this->requests[$hash] ?? null;

        if ($request === null) {
            return null;
        }

        unset($this->requests[$hash]);

        if ($this->minExpiresAt !== null && $request->expiresAt <= $this->minExpiresAt) {
            $this->minExpiresAt = null;
        }

        if ($request->isExpired($this->now())) {
            return null;
        }

        return $request;
    }

    public function delete(string $requestUri): void
    {
        if ($requestUri !== '') {
            $hash = TokenGenerator::hash($requestUri);
            $request = $this->requests[$hash] ?? null;
            unset($this->requests[$hash]);

            if ($request !== null && $this->minExpiresAt !== null && $request->expiresAt <= $this->minExpiresAt) {
                $this->minExpiresAt = null;
            }
        }
    }

    public function purge(): void
    {
        if ($this->requests === []) {
            return;
        }

        $now = $this->now();

        if ($this->minExpiresAt !== null && $now < $this->minExpiresAt) {
            return;
        }

        $minExpiresAt = null;

        foreach ($this->requests as $hash => $request) {
            if ($request->isExpired($now)) {
                unset($this->requests[$hash]);

                continue;
            }

            if ($minExpiresAt === null || $request->expiresAt < $minExpiresAt) {
                $minExpiresAt = $request->expiresAt;
            }
        }

        $this->minExpiresAt = $minExpiresAt;
    }

    public function count(): int
    {
        $this->purge();

        return count($this->requests);
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
