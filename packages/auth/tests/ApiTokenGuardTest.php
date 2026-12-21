<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\ApiTokenGuard;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\ApiTokenOptions;
use Renesans\Auth\AuthContext;
use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\AuthenticationException;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryApiTokenStore;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\JwtGuard;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\RequireAbilityMiddleware;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Cookie\CookieJar;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\Session;

final class ApiTokenGuardTest extends TestCase
{
    use AuthTestSupport;

    private int $now = 1000;

    private InMemoryUserProvider $provider;

    private InMemoryApiTokenStore $store;

    private ApiTokenManager $tokenManager;

    private ApiTokenGuard $guard;

    private SessionGuard $sessionGuard;

    private JwtGuard $jwtGuard;

    private Gate $gate;

    private AuthManager $manager;

    protected function setUp(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $hasher = $this->fastHasher();
        $this->provider = new InMemoryUserProvider();
        $this->provider->add(
            new GenericUser('u-1', $hasher->hash('Secret123'), ['editor'], ['posts.update', 'posts.delete'], ['name' => 'Alice']),
            ['email' => 'alice@example.com'],
        );
        $this->provider->add(new GenericUser('u-2', $hasher->hash('Other123'), ['user'], ['posts.delete']), ['email' => 'bob@example.com']);
        $this->store = new InMemoryApiTokenStore();
        $this->tokenManager = new ApiTokenManager($this->store, new ApiTokenOptions(), $clock);
        $this->guard = new ApiTokenGuard($this->tokenManager, $this->provider);
        $this->sessionGuard = new SessionGuard($this->provider);
        $this->jwtGuard = new JwtGuard($this->provider, $this->jwtManager($clock), clock: $clock);
        $this->gate = new Gate();
        $this->gate->define('posts.publish', static fn (): bool => true);
        $this->manager = new AuthManager(
            $this->sessionGuard,
            new PasswordAuthenticator($this->provider, $hasher),
            $this->jwtGuard,
            new RememberMeManager(new InMemoryRememberTokenStore(), $this->provider, new RememberMeOptions(), $clock),
            $this->gate,
            $this->guard,
        );
    }

    #[Test]
    public function guardAuthenticatesBearerAndApiKeyTokens(): void
    {
        $issued = $this->tokenManager->issue('u-1', 'CI', ['posts.update']);

        $bearerRequest = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('Authorization', 'Bearer ' . $issued->plainToken);
        $apiKeyRequest = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('X-API-Key', $issued->plainToken);

        self::assertTrue($this->guard->hasToken($bearerRequest));
        self::assertSame('u-1', $this->guard->authenticate($bearerRequest)?->getAuthIdentifier());
        self::assertSame('u-1', $this->guard->authenticate($apiKeyRequest)?->getAuthIdentifier());
        self::assertSame('u-1', $this->guard->authenticateToken($issued->plainToken)?->getAuthIdentifier());
        self::assertNull($this->guard->authenticate(new ServerRequest('GET', 'https://example.com/')));
        self::assertNull($this->guard->authenticate(
            (new ServerRequest('GET', 'https://example.com/'))->withHeader('Authorization', 'Bearer invalid'),
        ));

        $result = $this->guard->authenticateResult($apiKeyRequest);
        self::assertNotNull($result);
        self::assertSame(['posts.update'], $result->permissions());
        self::assertSame($this->now, $result->token->lastUsedAt);
        self::assertSame($this->now, $this->store->findById($issued->token->id)?->lastUsedAt);
    }

    #[Test]
    public function guardSupportsHeaderOptionsMissingUsersAndStatelessOperations(): void
    {
        $issued = $this->tokenManager->issue('u-1', 'CI');
        $ghost = $this->tokenManager->issue('ghost', 'Ghost');
        $bearerOnly = new ApiTokenGuard($this->tokenManager, $this->provider, true, false);
        $apiKeyOnly = new ApiTokenGuard($this->tokenManager, $this->provider, false, true);

        $bearerRequest = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('Authorization', 'Bearer ' . $issued->plainToken);
        $apiKeyRequest = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('X-API-Key', $issued->plainToken);

        self::assertNotNull($bearerOnly->authenticate($bearerRequest));
        self::assertNull($bearerOnly->authenticate($apiKeyRequest));
        self::assertNull($apiKeyOnly->authenticate($bearerRequest));
        self::assertNotNull($apiKeyOnly->authenticate($apiKeyRequest));

        $ghostRequest = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('Authorization', 'Bearer ' . $ghost->plainToken);
        self::assertNull($this->guard->authenticate($ghostRequest));

        $issuedViaGuard = $this->guard->issueToken('u-1', 'Guard issued');
        self::assertSame('u-1', $this->tokenManager->find($issuedViaGuard->plainToken)?->userId);

        foreach ([
            fn () => $this->guard->login(new ServerRequest('GET', 'https://example.com/'), new GenericUser('u-1')),
            fn () => $this->guard->logout(new ServerRequest('GET', 'https://example.com/')),
            static fn () => new ApiTokenGuard(
                new ApiTokenManager(new InMemoryApiTokenStore()),
                new InMemoryUserProvider(),
                apiKeyHeader: 'bad header',
            ),
        ] as $call) {
            try {
                $call();
                self::fail('Expected AuthenticationException or InvalidArgumentException.');
            } catch (AuthenticationException|\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function authManagerAuthenticatesApiTokenAndAppliesTokenPermissions(): void
    {
        $issued = $this->tokenManager->issue('u-1', 'Scoped', ['posts.update']);
        $request = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('Authorization', 'Bearer ' . $issued->plainToken);

        $context = $this->manager->authenticate($request);

        self::assertTrue($context->isAuthenticated());
        self::assertSame('u-1', $context->id());
        self::assertSame('api', $context->guard());
        self::assertTrue($context->isApiToken());
        self::assertSame(['posts.update'], $context->apiTokenPermissions());
        self::assertFalse($context->viaRemember());
        self::assertTrue($context->hasPermission('posts.update'));
        self::assertFalse($context->hasPermission('posts.delete'));
        self::assertTrue($context->can('posts.update'));
        self::assertFalse($context->can('posts.delete'));
        self::assertFalse($context->can('posts.publish'));

        $deleteScoped = $this->tokenManager->issue('u-1', 'Delete', ['posts.delete', 'posts.publish']);
        $deleteRequest = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('X-API-Key', $deleteScoped->plainToken);
        $deleteContext = $this->manager->authenticate($deleteRequest);

        self::assertTrue($deleteContext->can('posts.delete'));
        self::assertTrue($deleteContext->can('posts.publish'));
        self::assertFalse($deleteContext->can('posts.update'));
        self::assertSame('api', $deleteContext->guard());

        $emptyScoped = $this->tokenManager->issue('u-1', 'No permissions');
        $emptyContext = $this->manager->authenticate(
            (new ServerRequest('GET', 'https://example.com/'))->withHeader('Authorization', 'Bearer ' . $emptyScoped->plainToken),
        );
        self::assertFalse($emptyContext->can('posts.delete'));
        self::assertFalse($emptyContext->can('posts.update'));
        self::assertFalse($emptyContext->can('posts.publish'));
        self::assertFalse($emptyContext->hasPermission('posts.delete'));

        $wildcard = $this->tokenManager->issue('u-1', 'Wildcard', ['*']);
        $wildcardContext = $this->manager->authenticate(
            (new ServerRequest('GET', 'https://example.com/'))->withHeader('Authorization', 'Bearer ' . $wildcard->plainToken),
        );
        self::assertTrue($wildcardContext->can('posts.delete'));
        self::assertTrue($wildcardContext->can('posts.publish'));
    }

    #[Test]
    public function authManagerPriorityPreservesJwtSessionAndApiFallback(): void
    {
        $user1 = $this->provider->retrieveById('u-1');
        $user2 = $this->provider->retrieveById('u-2');
        self::assertNotNull($user1);
        self::assertNotNull($user2);
        $jwtToken = $this->jwtGuard->issueToken($user2);
        $apiToken = $this->tokenManager->issue('u-1', 'API');
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');

        $jwtAndApi = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('Authorization', 'Bearer ' . $jwtToken)
            ->withHeader('X-API-Key', $apiToken->plainToken);
        $jwtContext = $this->manager->authenticate($jwtAndApi);
        self::assertSame('u-2', $jwtContext->id());
        self::assertSame('jwt', $jwtContext->guard());

        $invalidJwtValidApi = (new ServerRequest('GET', 'https://example.com/'))
            ->withAttribute(Session::class, $session)
            ->withHeader('Authorization', 'Bearer ' . $apiToken->plainToken);
        $apiContext = $this->manager->authenticate($invalidJwtValidApi);
        self::assertSame('u-1', $apiContext->id());
        self::assertSame('api', $apiContext->guard());

        $invalidJwtAndApi = (new ServerRequest('GET', 'https://example.com/'))
            ->withAttribute(Session::class, $session)
            ->withHeader('Authorization', 'Bearer invalid-token');
        $guestContext = $this->manager->authenticate($invalidJwtAndApi);
        self::assertFalse($guestContext->isAuthenticated());
        self::assertSame('jwt', $guestContext->guard());

        $sessionAndApi = (new ServerRequest('GET', 'https://example.com/'))
            ->withAttribute(Session::class, $session)
            ->withHeader('X-API-Key', $apiToken->plainToken);
        $sessionContext = $this->manager->authenticate($sessionAndApi);
        self::assertSame('session', $sessionContext->guard());
        self::assertSame('u-1', $sessionContext->id());
    }

    #[Test]
    public function middlewareEnforcesApiTokenPermissions(): void
    {
        $gate = new Gate();
        $store = new InMemoryApiTokenStore();
        $manager = new AuthManager(
            $this->sessionGuard,
            new PasswordAuthenticator($this->provider, $this->fastHasher()),
            null,
            null,
            $gate,
            $this->guard,
        );
        $middleware = new AuthMiddleware($manager);
        $okHandler = $this->handler(static fn (): ResponseInterface => new Response(200, [], 'ok'));
        $issued = $this->tokenManager->issue('u-1', 'Scoped', ['posts.update']);
        $request = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('Authorization', 'Bearer ' . $issued->plainToken);

        $allowedInner = $this->handler(function (ServerRequestInterface $request) use ($okHandler): ResponseInterface {
            $context = AuthMiddleware::contextFromRequest($request);
            self::assertInstanceOf(AuthContext::class, $context);
            self::assertSame('api', $context->guard());
            self::assertSame(['posts.update'], $context->apiTokenPermissions());

            return $okHandler->handle($request);
        });
        $allowed = $middleware->process($request, $this->handler(
            static fn (ServerRequestInterface $request): ResponseInterface => (new RequireAbilityMiddleware('posts.update'))->process($request, $allowedInner),
        ));
        self::assertSame(200, $allowed->getStatusCode());

        $forbidden = $middleware->process($request, $this->handler(
            static fn (ServerRequestInterface $request): ResponseInterface => (new RequireAbilityMiddleware('posts.delete'))->process($request, $okHandler),
        ));
        self::assertSame(403, $forbidden->getStatusCode());
        self::assertSame('Forbidden', (string) $forbidden->getBody());
    }
    #[Test]
    public function guardRejectsRevokedAndExpiredTokensWhileKeepingPermissions(): void
    {
        $expired = $this->tokenManager->issue('u-1', 'Expired', ['posts.update'], 1001);
        self::assertNull($this->guard->authenticateTokenResult($expired->plainToken, 1001));

        $active = $this->tokenManager->issue('u-1', 'Active', ['posts.update']);
        $request = (new ServerRequest('GET', 'https://example.com/'))
            ->withHeader('X-API-Key', $active->plainToken);
        $result = $this->guard->authenticateResult($request);
        self::assertNotNull($result);
        self::assertSame(['posts.update'], $result->permissions());

        $context = $this->manager->authenticate($request);
        self::assertSame('api', $context->guard());
        self::assertTrue($context->can('posts.update'));
        self::assertFalse($context->can('posts.delete'));

        self::assertNotNull($this->tokenManager->revoke($active->token->id));
        self::assertNull($this->guard->authenticateTokenResult($active->plainToken));
        self::assertFalse($this->manager->authenticate($request)->isAuthenticated());
    }


}
