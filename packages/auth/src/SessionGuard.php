<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Session\Session;

final class SessionGuard implements GuardInterface
{
    public function __construct(
        private readonly UserProviderInterface $provider,
        private readonly string $sessionKey = 'auth.user_id',
    ) {
        if ($sessionKey === '' || str_contains($sessionKey, "\0")) {
            throw new InvalidArgumentException('Session key must be a non-empty string without null bytes.');
        }
    }

    public function authenticate(ServerRequestInterface $request): ?UserInterface
    {
        $session = $request->getAttribute(Session::class);

        if (!$session instanceof Session) {
            return null;
        }

        $id = self::normalizeIdentifier($session->get($this->sessionKey));

        if ($id === null) {
            return null;
        }

        $user = $this->provider->retrieveById($id);

        if ($user === null) {
            $session->remove($this->sessionKey);
        }

        return $user;
    }

    public function login(ServerRequestInterface $request, UserInterface $user): void
    {
        $session = $request->getAttribute(Session::class);

        if (!$session instanceof Session) {
            throw new AuthenticationException(
                'Session is not available in the request. Ensure SessionMiddleware runs before SessionGuard.',
            );
        }

        $session->set($this->sessionKey, $user->getAuthIdentifier());
        $session->regenerate();
        $session->regenerateCsrfToken();
    }

    public function logout(ServerRequestInterface $request): void
    {
        $session = $request->getAttribute(Session::class);

        if (!$session instanceof Session) {
            return;
        }

        $session->remove($this->sessionKey);
        $session->regenerate();
        $session->regenerateCsrfToken();
    }

    public function id(ServerRequestInterface $request): ?string
    {
        $session = $request->getAttribute(Session::class);

        if (!$session instanceof Session) {
            return null;
        }

        return self::normalizeIdentifier($session->get($this->sessionKey));
    }

    public function sessionKey(): string
    {
        return $this->sessionKey;
    }

    private static function normalizeIdentifier(mixed $id): ?string
    {
        if (is_int($id)) {
            $id = (string) $id;
        }

        return is_string($id) && $id !== '' ? $id : null;
    }
}
