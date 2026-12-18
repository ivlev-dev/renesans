<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Session\SessionMiddleware;

final class AuthManager
{
    private ?Gate $gate;

    public function __construct(
        private readonly SessionGuard $sessionGuard,
        private readonly PasswordAuthenticator $authenticator,
        private readonly ?JwtGuard $jwtGuard = null,
        private readonly ?RememberMeManager $rememberMe = null,
        ?Gate $gate = null,
        private readonly ?ApiTokenGuard $apiTokenGuard = null,
    ) {
        $this->gate = $gate;
    }

    public function authenticate(ServerRequestInterface $request): AuthContext
    {
        $gate = $this->gate();

        if ($this->jwtGuard !== null) {
            $token = JwtGuard::bearerToken($request);

            if ($token !== null) {
                $user = $this->jwtGuard->authenticateToken($token);

                if ($user !== null) {
                    return new AuthContext($user, 'jwt', $gate, false);
                }

                if ($this->apiTokenGuard !== null) {
                    $apiResult = $this->authenticateApiTokenGuard($request, $this->apiTokenGuard);

                    if ($apiResult !== null) {
                        return $this->apiContext($apiResult, $gate);
                    }
                }

                return new AuthContext(null, 'jwt', $gate, false);
            }
        }

        $user = $this->sessionGuard->authenticate($request);

        if ($user !== null) {
            return new AuthContext($user, 'session', $gate, false);
        }

        if ($this->apiTokenGuard !== null) {
            $apiResult = $this->authenticateApiTokenGuard($request, $this->apiTokenGuard);

            if ($apiResult !== null) {
                return $this->apiContext($apiResult, $gate);
            }
        }

        if ($this->rememberMe !== null) {
            $result = $this->rememberMe->authenticate($request);

            if ($result->cookie !== null) {
                $this->queueCookie($request, $result->cookie);
            }

            if ($result->forgetCookie !== null) {
                $this->queueCookie($request, $result->forgetCookie);
            }

            if ($result->user !== null) {
                if (SessionMiddleware::sessionFromRequest($request) !== null) {
                    $this->sessionGuard->login($request, $result->user);
                }

                return new AuthContext($result->user, 'session', $gate, true);
            }
        }

        return new AuthContext(null, 'session', $gate, false);
    }

    public function context(ServerRequestInterface $request): AuthContext
    {
        $context = $request->getAttribute(AuthContext::class);

        if ($context instanceof AuthContext) {
            return $context;
        }

        return $this->authenticate($request);
    }

    public function user(ServerRequestInterface $request): ?UserInterface
    {
        return $this->context($request)->user();
    }

    public function check(ServerRequestInterface $request): bool
    {
        return $this->context($request)->isAuthenticated();
    }

    public function guest(ServerRequestInterface $request): bool
    {
        return !$this->check($request);
    }

    public function id(ServerRequestInterface $request): ?string
    {
        return $this->context($request)->id();
    }

    /**
     * @param array<string, mixed> $credentials
     */
    public function attempt(ServerRequestInterface $request, array $credentials, bool $remember = false): ?UserInterface
    {
        $user = $this->authenticator->validate($credentials);

        if ($user === null) {
            return null;
        }

        $this->sessionGuard->login($request, $user);

        if ($remember && $this->rememberMe !== null) {
            $this->queueCookie($request, $this->rememberMe->login($request, $user));
        }

        return $user;
    }

    public function login(ServerRequestInterface $request, UserInterface $user, bool $remember = false): void
    {
        $this->sessionGuard->login($request, $user);

        if ($remember && $this->rememberMe !== null) {
            $this->queueCookie($request, $this->rememberMe->login($request, $user));
        }
    }

    public function logout(ServerRequestInterface $request): void
    {
        $this->sessionGuard->logout($request);

        if ($this->rememberMe !== null) {
            $forget = $this->rememberMe->logout($request);

            if ($forget !== null) {
                $this->queueCookie($request, $forget);
            }
        }
    }

    public function gate(): Gate
    {
        return $this->gate ??= new Gate();
    }

    public function can(ServerRequestInterface $request, string $ability, mixed ...$arguments): bool
    {
        return $this->context($request)->can($ability, ...$arguments);
    }

    public function authorize(ServerRequestInterface $request, string $ability, mixed ...$arguments): void
    {
        $this->context($request)->authorize($ability, ...$arguments);
    }

    public function queueCookie(ServerRequestInterface $request, Cookie $cookie): void
    {
        $jar = CookieMiddleware::jarFromRequest($request);

        if ($jar !== null) {
            $jar->set($cookie);
        }
    }

    public function apiTokenGuard(): ?ApiTokenGuard
    {
        return $this->apiTokenGuard;
    }

    private function authenticateApiTokenGuard(ServerRequestInterface $request, ApiTokenGuard $guard): ?ApiTokenAuthenticationResult
    {
        foreach ($guard->tokensFromRequest($request) as $token) {
            $result = $guard->authenticateTokenResult($token);

            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    private function apiContext(ApiTokenAuthenticationResult $result, Gate $gate): AuthContext
    {
        return new AuthContext($result->user, 'api', $gate, false, $result->token->permissions);
    }
}
