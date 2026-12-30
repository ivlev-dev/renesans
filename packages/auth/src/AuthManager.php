<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditLogInterface;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditTrail;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Auth\Rbac\AccessControl;
use Renesans\Auth\Rbac\AccessControlRegistryInterface;
use Renesans\Auth\Rbac\Gate;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieMiddleware;

final class AuthManager
{
    private ?Gate $gate;

    private readonly GuardRegistry $guards;

    private readonly ?AccessControl $accessControl;

    private readonly AuditTrail $audit;

    private readonly ?RememberMeManager $rememberMe;

    private readonly ?ApiTokenGuard $apiTokenGuard;

    public function __construct(
        private readonly SessionGuard $sessionGuard,
        private readonly PasswordAuthenticator $authenticator,
        ?JwtGuard $jwtGuard = null,
        ?RememberMeManager $rememberMe = null,
        ?Gate $gate = null,
        ?ApiTokenGuard $apiTokenGuard = null,
        ?GuardRegistry $guards = null,
        AccessControlRegistryInterface|AccessControl|null $accessControl = null,
        AuditLogInterface|AuditTrail|null $audit = null,
    ) {
        $this->rememberMe = $rememberMe;
        $this->apiTokenGuard = $apiTokenGuard;
        $this->accessControl = match (true) {
            $accessControl === null => null,
            $accessControl instanceof AccessControl => $accessControl,
            default => new AccessControl($accessControl),
        };

        if ($gate !== null && $this->accessControl !== null) {
            $gate->useAccessControl($this->accessControl);
        }

        $this->gate = $gate;
        $this->guards = $guards ?? self::defaultGuardRegistry($sessionGuard, $jwtGuard, $apiTokenGuard, $rememberMe);
        $this->audit = AuditTrail::resolve($audit);
    }

    public function authenticate(ServerRequestInterface $request, ?string $guard = null): AuthContext
    {
        if ($guard !== null) {
            return $this->authenticateUsing($request, $guard);
        }

        $gate = $this->gate();
        $context = $this->runChain($request, $gate, $this->guards->all());

        return $context ?? new AuthContext(null, $this->defaultGuestGuardName(), $gate, false);
    }

    public function authenticateUsing(ServerRequestInterface $request, string $guard): AuthContext
    {
        $instance = $this->guards->getOrFail($guard);
        $gate = $this->gate();
        $context = $this->attemptGuard($request, $guard, $instance, $gate, false);

        return $context ?? new AuthContext(null, self::guestGuardNameFor($guard, $instance), $gate, false);
    }

    /**
     * @param list<string> $guardNames
     */
    public function authenticateChain(ServerRequestInterface $request, array $guardNames): AuthContext
    {
        if ($guardNames === []) {
            throw new InvalidArgumentException('Guard chain must not be empty.');
        }

        $gate = $this->gate();
        $chain = [];
        $lastName = $guardNames[count($guardNames) - 1];

        foreach ($guardNames as $name) {
            if ($name === '') {
                throw new InvalidArgumentException('Guard chain entries must be non-empty guard names.');
            }

            $chain[$name] = $this->guards->getOrFail($name);
        }

        $lastGuard = $chain[$lastName];
        $context = $this->runChain($request, $gate, $chain);

        if ($context !== null) {
            return $context;
        }

        return new AuthContext(null, self::guestGuardNameFor($lastName, $lastGuard), $gate, false);
    }

    public function guards(): GuardRegistry
    {
        return $this->guards;
    }

    public function guard(string $name): GuardInterface
    {
        return $this->guards->getOrFail($name);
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
            $this->audit->record(
                AuditAction::AUTH_LOGIN_FAILED,
                AuditOutcome::FAILURE,
                actorType: AuditAction::ACTOR_ANONYMOUS,
                request: $request,
                metadata: ['method' => 'password', 'remember' => $remember, 'reason' => 'invalid_credentials'],
            );

            return null;
        }

        $this->login($request, $user, $remember, 'password');

        return $user;
    }

    public function login(
        ServerRequestInterface $request,
        UserInterface $user,
        bool $remember = false,
        string $method = 'session',
    ): void {
        $this->resolveSessionGuard()->login($request, $user);

        $rememberMe = $this->rememberMeManager();

        if ($remember && $rememberMe !== null) {
            $this->queueCookie($request, $rememberMe->login($request, $user));
        }

        $userId = $user->getAuthIdentifier();
        $this->audit->record(
            AuditAction::AUTH_LOGIN_SUCCESS,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            request: $request,
            resource: 'user:' . $userId,
            metadata: ['method' => $method, 'remember' => $remember],
        );
    }

    public function logout(ServerRequestInterface $request): void
    {
        $context = $request->getAttribute(AuthContext::class);
        $sessionGuard = $this->resolveSessionGuard();
        $userId = $context instanceof AuthContext ? $context->id() : $sessionGuard->id($request);
        $actorType = $userId !== null ? AuditAction::ACTOR_USER : AuditAction::ACTOR_ANONYMOUS;

        $sessionGuard->logout($request);

        $rememberMe = $this->rememberMeManager();

        if ($rememberMe !== null) {
            $forget = $rememberMe->logout($request);

            if ($forget !== null) {
                $this->queueCookie($request, $forget);
            }
        }

        $this->audit->record(
            AuditAction::AUTH_LOGOUT,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: $actorType,
            request: $request,
            resource: $userId !== null ? 'user:' . $userId : 'session',
        );
        $this->audit->record(
            AuditAction::SESSION_INVALIDATED,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: $actorType,
            request: $request,
            resource: $userId !== null ? 'user:' . $userId : 'session',
            metadata: ['reason' => 'logout'],
        );
    }

    public function gate(): Gate
    {
        return $this->gate ??= new Gate($this->accessControl);
    }

    public function accessControl(): ?AccessControl
    {
        return $this->accessControl;
    }

    public function auditTrail(): AuditTrail
    {
        return $this->audit;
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
        if ($this->apiTokenGuard !== null) {
            return $this->apiTokenGuard;
        }

        $found = $this->findApiTokenGuard();

        return $found !== null ? $found[1] : null;
    }

    /**
     * @param array<string, GuardInterface> $guards
     */
    private function runChain(ServerRequestInterface $request, Gate $gate, array $guards): ?AuthContext
    {
        foreach ($guards as $name => $guard) {
            $context = $this->attemptGuard($request, $name, $guard, $gate, true);

            if ($context !== null) {
                return $context;
            }
        }

        return null;
    }

    private function attemptGuard(
        ServerRequestInterface $request,
        string $name,
        GuardInterface $guard,
        Gate $gate,
        bool $allowApiTokenFallback,
    ): ?AuthContext {
        if ($guard instanceof JwtGuard) {
            $token = JwtGuard::bearerToken($request);

            if ($token === null) {
                return null;
            }

            $user = $guard->authenticateToken($token);

            if ($user !== null) {
                $userId = $user->getAuthIdentifier();
                $this->audit->record(
                    AuditAction::AUTH_LOGIN_SUCCESS,
                    AuditOutcome::SUCCESS,
                    actorId: $userId,
                    actorType: AuditAction::ACTOR_USER,
                    request: $request,
                    resource: 'user:' . $userId,
                    metadata: ['method' => 'jwt'],
                );

                return new AuthContext($user, $name, $gate, false);
            }

            $this->audit->record(
                AuditAction::AUTH_LOGIN_FAILED,
                AuditOutcome::FAILURE,
                actorType: AuditAction::ACTOR_ANONYMOUS,
                request: $request,
                metadata: ['method' => 'jwt', 'reason' => 'invalid_token'],
            );

            if ($allowApiTokenFallback) {
                $api = $this->findApiTokenGuard();

                if ($api !== null) {
                    $apiResult = $this->authenticateApiTokenGuard($request, $api[1]);

                    if ($apiResult !== null) {
                        $this->recordApiTokenSuccess($request, $api[0], $apiResult);

                        return $this->apiContext($apiResult, $gate, $api[0]);
                    }
                }
            }

            return new AuthContext(null, $name, $gate, false);
        }

        if ($guard instanceof SessionGuard) {
            $user = $guard->authenticate($request);

            return $user !== null ? new AuthContext($user, $name, $gate, false) : null;
        }

        if ($guard instanceof ApiTokenGuard) {
            $tokens = $guard->tokensFromRequest($request);

            if ($tokens === []) {
                return null;
            }

            foreach ($tokens as $token) {
                $apiResult = $guard->authenticateTokenResult($token);

                if ($apiResult !== null) {
                    $this->recordApiTokenSuccess($request, $name, $apiResult);

                    return $this->apiContext($apiResult, $gate, $name);
                }
            }

            $this->audit->record(
                AuditAction::AUTH_LOGIN_FAILED,
                AuditOutcome::FAILURE,
                actorType: AuditAction::ACTOR_ANONYMOUS,
                request: $request,
                metadata: ['method' => 'api_token', 'reason' => 'invalid_token'],
            );

            return null;
        }

        if ($guard instanceof RememberMeGuard) {
            $result = $guard->authenticateResult($request);

            if ($result->user !== null) {
                $userId = $result->user->getAuthIdentifier();
                $this->audit->record(
                    AuditAction::AUTH_LOGIN_SUCCESS,
                    AuditOutcome::SUCCESS,
                    actorId: $userId,
                    actorType: AuditAction::ACTOR_USER,
                    request: $request,
                    resource: 'user:' . $userId,
                    metadata: ['method' => 'remember', 'remember' => true, 'via_remember' => true],
                );

                return new AuthContext($result->user, $guard->contextGuard(), $gate, true);
            }

            return null;
        }

        $user = $guard->authenticate($request);

        return $user !== null ? new AuthContext($user, $name, $gate, false) : null;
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

    private function apiContext(ApiTokenAuthenticationResult $result, Gate $gate, string $guardName = 'api'): AuthContext
    {
        return new AuthContext($result->user, $guardName, $gate, false, $result->token->permissions);
    }

    private function recordApiTokenSuccess(
        ServerRequestInterface $request,
        string $guardName,
        ApiTokenAuthenticationResult $result,
    ): void {
        $userId = $result->user->getAuthIdentifier();
        $this->audit->record(
            AuditAction::AUTH_LOGIN_SUCCESS,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            request: $request,
            resource: 'user:' . $userId,
            metadata: [
                'method' => 'api_token',
                'token_id' => $result->token->id,
                'guard' => $guardName,
            ],
        );
    }

    private function resolveSessionGuard(): SessionGuard
    {
        $registered = $this->guards->get('session');

        if ($registered instanceof SessionGuard) {
            return $registered;
        }

        foreach ($this->guards->all() as $guard) {
            if ($guard instanceof SessionGuard) {
                return $guard;
            }
        }

        return $this->sessionGuard;
    }

    private function rememberMeManager(): ?RememberMeManager
    {
        if ($this->rememberMe !== null) {
            return $this->rememberMe;
        }

        foreach ($this->guards->all() as $guard) {
            if ($guard instanceof RememberMeGuard) {
                return $guard->rememberMe();
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: ApiTokenGuard}|null
     */
    private function findApiTokenGuard(): ?array
    {
        $named = $this->guards->get('api');

        if ($named instanceof ApiTokenGuard) {
            return ['api', $named];
        }

        foreach ($this->guards->all() as $name => $guard) {
            if ($guard instanceof ApiTokenGuard) {
                return [$name, $guard];
            }
        }

        return null;
    }

    private static function defaultGuardRegistry(
        SessionGuard $sessionGuard,
        ?JwtGuard $jwtGuard,
        ?ApiTokenGuard $apiTokenGuard,
        ?RememberMeManager $rememberMe,
    ): GuardRegistry {
        $registry = new GuardRegistry();

        if ($jwtGuard !== null) {
            $registry->register('jwt', $jwtGuard);
        }

        $registry->register('session', $sessionGuard);

        if ($apiTokenGuard !== null) {
            $registry->register('api', $apiTokenGuard);
        }

        if ($rememberMe !== null) {
            $registry->register('remember', new RememberMeGuard($rememberMe, $sessionGuard));
        }

        return $registry;
    }

    private function defaultGuestGuardName(): string
    {
        if ($this->guards->has('session')) {
            return 'session';
        }

        $names = $this->guards->names();

        return $names !== [] ? $names[0] : 'session';
    }

    private static function guestGuardNameFor(string $name, GuardInterface $guard): string
    {
        return $guard instanceof RememberMeGuard ? $guard->contextGuard() : $name;
    }
}
