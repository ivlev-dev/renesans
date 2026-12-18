<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Session\SessionMiddleware;

final class SessionTwoFactorChallengeStore implements TwoFactorChallengeStoreInterface
{
    public function __construct(
        private readonly string $sessionKey = 'auth.two_factor_challenge',
    ) {
        if ($this->sessionKey === '' || str_contains($this->sessionKey, "\0")) {
            throw new InvalidArgumentException('Session key must be a non-empty string without null bytes.');
        }
    }

    public function get(ServerRequestInterface $request): ?TwoFactorChallenge
    {
        $session = SessionMiddleware::sessionFromRequest($request);

        if ($session === null) {
            return null;
        }

        $raw = $session->get($this->sessionKey);

        if (!is_array($raw)) {
            return null;
        }

        return TwoFactorChallenge::fromArray($raw);
    }

    public function put(ServerRequestInterface $request, TwoFactorChallenge $challenge): void
    {
        $session = SessionMiddleware::sessionFromRequest($request);

        if ($session === null) {
            throw new TwoFactorException(
                'Session is not available in the request. Ensure SessionMiddleware runs before two-factor authentication.',
            );
        }

        $session->set($this->sessionKey, $challenge->toArray());
    }

    public function remove(ServerRequestInterface $request): void
    {
        SessionMiddleware::sessionFromRequest($request)?->remove($this->sessionKey);
    }

    public function sessionKey(): string
    {
        return $this->sessionKey;
    }
}
