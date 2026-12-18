<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

final class TwoFactorChallengeManager
{
    public function __construct(
        private readonly TwoFactorOptions $options,
        private readonly TwoFactorChallengeStoreInterface $store = new SessionTwoFactorChallengeStore(),
    ) {
    }

    public function options(): TwoFactorOptions
    {
        return $this->options;
    }

    public function store(): TwoFactorChallengeStoreInterface
    {
        return $this->store;
    }

    public function begin(ServerRequestInterface $request, string $userId, bool $remember = false): TwoFactorChallenge
    {
        if (trim($userId) === '' || str_contains($userId, "\0")) {
            throw new InvalidArgumentException('User ID must be a non-empty string without null bytes.');
        }

        $challenge = new TwoFactorChallenge(
            $userId,
            $remember,
            $this->options->now() + $this->options->challengeTtl,
        );
        $this->store->put($request, $challenge);

        return $challenge;
    }

    public function current(ServerRequestInterface $request): ?TwoFactorChallenge
    {
        return $this->store->get($request);
    }

    public function isPending(ServerRequestInterface $request): bool
    {
        $challenge = $this->current($request);

        if ($challenge === null) {
            return false;
        }

        return !$challenge->isExpired($this->options->now())
            && !$challenge->isExhausted($this->options->maxAttempts);
    }

    public function pendingUserId(ServerRequestInterface $request): ?string
    {
        $challenge = $this->store->get($request);

        if ($challenge === null) {
            return null;
        }

        if (
            $challenge->isExpired($this->options->now())
            || $challenge->isExhausted($this->options->maxAttempts)
        ) {
            return null;
        }

        return $challenge->userId;
    }

    public function recordFailure(ServerRequestInterface $request): ?TwoFactorChallenge
    {
        $challenge = $this->store->get($request);

        if ($challenge === null) {
            return null;
        }

        $attempts = $challenge->attempts + 1;

        if ($attempts >= $this->options->maxAttempts) {
            $this->store->remove($request);

            return null;
        }

        $updated = new TwoFactorChallenge(
            $challenge->userId,
            $challenge->remember,
            $challenge->expiresAt,
            $attempts,
        );
        $this->store->put($request, $updated);

        return $updated;
    }

    public function complete(ServerRequestInterface $request): void
    {
        $this->store->remove($request);
    }

    public function clear(ServerRequestInterface $request): void
    {
        $this->store->remove($request);
    }
}
