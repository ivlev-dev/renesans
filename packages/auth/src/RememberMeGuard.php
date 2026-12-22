<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Session\SessionMiddleware;

final class RememberMeGuard implements GuardInterface
{
    public function __construct(
        private readonly RememberMeManager $rememberMe,
        private readonly SessionGuard $sessionGuard,
        private readonly string $contextGuard = 'session',
    ) {
        if ($this->contextGuard === '') {
            throw new InvalidArgumentException('Remember-me context guard name must not be empty.');
        }
    }

    public function authenticate(ServerRequestInterface $request): ?UserInterface
    {
        return $this->authenticateResult($request)->user;
    }

    public function authenticateResult(ServerRequestInterface $request): RememberAuthenticationResult
    {
        $result = $this->rememberMe->authenticate($request);

        if ($result->cookie !== null) {
            self::queueCookie($request, $result->cookie);
        }

        if ($result->forgetCookie !== null) {
            self::queueCookie($request, $result->forgetCookie);
        }

        if ($result->user !== null && SessionMiddleware::sessionFromRequest($request) !== null) {
            $this->sessionGuard->login($request, $result->user);
        }

        return $result;
    }

    public function login(ServerRequestInterface $request, UserInterface $user): void
    {
        throw new AuthenticationException('Remember-me guard does not support login.');
    }

    public function logout(ServerRequestInterface $request): void
    {
        throw new AuthenticationException('Remember-me guard does not support logout.');
    }

    public function rememberMe(): RememberMeManager
    {
        return $this->rememberMe;
    }

    public function sessionGuard(): SessionGuard
    {
        return $this->sessionGuard;
    }

    public function contextGuard(): string
    {
        return $this->contextGuard;
    }

    private static function queueCookie(ServerRequestInterface $request, Cookie $cookie): void
    {
        $jar = CookieMiddleware::jarFromRequest($request);

        if ($jar !== null) {
            $jar->set($cookie);
        }
    }
}
