<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\AuthContext;
use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasskeyException;
use Renesans\Auth\PasskeyLoginService;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\WebAuthn\CredentialNotFoundException;
use Renesans\Cookie\CookieJar;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\Session;
use Renesans\WebAuthn\AuthenticationException as WebAuthnAuthenticationException;
use Renesans\WebAuthn\AuthenticationResponse;
use Renesans\WebAuthn\ChallengeException;
use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\PasskeyManager;
use Renesans\WebAuthn\RegistrationResponse;
use Renesans\WebAuthn\Tests\Support\Authenticator;
use Renesans\WebAuthn\Tests\Support\TestKey;
use Renesans\WebAuthn\WebAuthnOptions;

final class PasskeyWebAuthnTest extends TestCase
{
    use AuthTestSupport;

    private InMemoryUserProvider $provider;

    private InMemoryCredentialStore $credentialStore;

    private InMemoryChallengeStore $challengeStore;

    private InMemoryRememberTokenStore $rememberStore;

    private RememberMeManager $rememberMe;

    private AuthManager $authManager;

    private PasskeyManager $webauthn;

    private PasskeyLoginService $service;

    protected function setUp(): void
    {
        $clock = static fn (): int => 1700000000;
        $hasher = $this->fastHasher();
        $this->provider = new InMemoryUserProvider();
        $this->provider->add(
            new GenericUser('u-1', $hasher->hash('Secret123'), ['user'], ['posts.read'], ['name' => 'Alice', 'email' => 'alice@example.com']),
            ['email' => 'alice@example.com'],
        );
        $this->credentialStore = new InMemoryCredentialStore($clock);
        $this->challengeStore = new InMemoryChallengeStore($clock);
        $this->rememberStore = new InMemoryRememberTokenStore();
        $this->rememberMe = new RememberMeManager(
            $this->rememberStore,
            $this->provider,
            new RememberMeOptions(lifetime: 3600, secure: false),
            $clock,
        );
        $this->authManager = new AuthManager(
            new SessionGuard($this->provider),
            new PasswordAuthenticator($this->provider, $hasher),
            null,
            $this->rememberMe,
            new Gate(),
        );
        $options = new WebAuthnOptions(
            rpId: 'example.com',
            rpName: 'Example RP',
            allowedOrigins: ['https://example.com'],
            timeout: 60000,
            clock: $clock,
        );
        $this->webauthn = new PasskeyManager($options, $this->credentialStore, $this->challengeStore);
        $this->service = new PasskeyLoginService($this->webauthn, $this->provider, $this->authManager, $clock);
    }

    #[Test]
    public function itRegistersPasskeyAuthenticatesAndEstablishesSessionAndRememberCookie(): void
    {
        $options = $this->service->beginRegistration('u-1', 'alice', 'Alice');
        self::assertSame(Base64Url::encode('u-1'), $options->publicKey['user']['id']);
        self::assertSame('alice', $options->publicKey['user']['name']);

        $key = Authenticator::key(-7);
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-1', 0x5d, 5);
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $clientData,
            Authenticator::noneAttestation($authData),
            ['internal'],
        ));

        $registered = $this->service->finishRegistration($response);
        self::assertSame('u-1', $registered->userId);
        self::assertSame($registered, $this->credentialStore->findByCredentialId($registered->credentialId));

        $authOptions = $this->service->beginAuthentication('u-1');
        self::assertSame([
            ['type' => 'public-key', 'id' => Base64Url::encode('cred-1')],
        ], $authOptions->publicKey['allowCredentials']);

        $session = new Session('sess');
        $jar = new CookieJar();
        $request = (new ServerRequest('POST', 'https://example.com/passkey/login'))
            ->withAttribute(Session::class, $session)
            ->withAttribute(CookieJar::class, $jar);
        $authResponse = $this->authenticationResponse($authOptions->challenge, 'cred-1', $key, 6, 'u-1');

        $result = $this->service->finishAuthentication($request, $authResponse, true);

        self::assertSame('u-1', $result->userId());
        self::assertSame($result->user, $result->user());
        self::assertTrue($result->remember());
        self::assertSame('u-1', $result->credential->userId);
        self::assertSame(6, $result->credential->newSignCount);
        self::assertSame('u-1', $session->get('auth.user_id'));
        self::assertTrue($session->isRegenerated());
        self::assertTrue($jar->has('renesans_remember'));
        self::assertSame(1, $this->rememberStore->count());

        $middleware = new AuthMiddleware($this->authManager);
        $context = null;
        $middlewareResponse = $middleware->process(
            (new ServerRequest('GET', 'https://example.com/me'))->withAttribute(Session::class, $session),
            $this->handler(function (ServerRequestInterface $request) use (&$context): ResponseInterface {
                $context = AuthMiddleware::contextFromRequest($request);

                return new Response(200, [], 'ok');
            }),
        );
        self::assertSame(200, $middlewareResponse->getStatusCode());
        self::assertInstanceOf(AuthContext::class, $context);
        self::assertTrue($context->isAuthenticated());
        self::assertSame('u-1', $context->id());
        self::assertSame('session', $context->guard());

        $this->expectException(ChallengeException::class);
        $this->service->finishAuthentication(new ServerRequest('POST', 'https://example.com/'), $authResponse);
    }

    #[Test]
    public function itSupportsDiscoverablePasskeyAuthenticationFromJson(): void
    {
        $this->registerCredential('u-1', 'cred-discoverable');
        $authOptions = $this->service->beginAuthentication();
        self::assertSame([], $authOptions->publicKey['allowCredentials']);

        $key = Authenticator::key(-7);
        $clientData = Authenticator::clientData('webauthn.get', $authOptions->challenge);
        $authData = Authenticator::authDataAuthentication('example.com', 0x1d, 7);
        $payload = Authenticator::authenticationResponse('cred-discoverable', $clientData, $authData, $key);
        $session = new Session('sess');

        $result = $this->service->finishAuthenticationFromJson(
            (new ServerRequest('POST', 'https://example.com/'))->withAttribute(Session::class, $session),
            json_encode($payload, JSON_THROW_ON_ERROR),
        );

        self::assertSame('u-1', $result->userId());
        self::assertSame('u-1', $session->get('auth.user_id'));
        self::assertFalse($result->remember());
    }

    #[Test]
    public function itRejectsUnknownUsersDuringRegistrationAndAuthentication(): void
    {
        foreach ([
            fn () => $this->service->beginRegistration('ghost', 'ghost', 'Ghost'),
            fn () => $this->service->beginAuthentication('ghost'),
        ] as $call) {
            try {
                $call();
                self::fail('Expected PasskeyException.');
            } catch (PasskeyException) {
                self::addToAssertionCount(1);
            }
        }

        $ghostCredential = $this->registerDirectly('ghost', 'cred-ghost');
        self::assertSame('ghost', $ghostCredential->userId);
        $authOptions = $this->service->beginAuthentication();
        $authResponse = $this->authenticationResponse(
            $authOptions->challenge,
            'cred-ghost',
            Authenticator::key(-7),
            6,
            'ghost',
        );

        $this->expectException(PasskeyException::class);
        $this->service->finishAuthentication(
            (new ServerRequest('POST', 'https://example.com/'))->withAttribute(Session::class, new Session('sess')),
            $authResponse,
        );
    }

    #[Test]
    public function itRejectsInvalidSignatureAndChallenge(): void
    {
        $this->registerCredential('u-1', 'cred-1');
        $key = Authenticator::key(-7);

        $options = $this->service->beginAuthentication('u-1');
        $clientData = Authenticator::clientData('webauthn.get', $options->challenge);
        $authData = Authenticator::authDataAuthentication('example.com', 0x1d, 6);
        $payload = Authenticator::authenticationResponse('cred-1', $clientData, $authData, $key, 'u-1');
        $payload['signature'] = Base64Url::encode(str_repeat("\x00", 64));

        try {
            $this->service->finishAuthentication(
                (new ServerRequest('POST', 'https://example.com/'))->withAttribute(Session::class, new Session('sess')),
                AuthenticationResponse::fromArray($payload),
            );
            self::fail('Expected authentication failure.');
        } catch (WebAuthnAuthenticationException) {
            self::addToAssertionCount(1);
        }

        $options = $this->service->beginAuthentication('u-1');
        $badClientData = Authenticator::clientData('webauthn.get', Base64Url::encode('wrong-challenge'));
        $authData = Authenticator::authDataAuthentication('example.com', 0x1d, 7);
        $badPayload = Authenticator::authenticationResponse('cred-1', $badClientData, $authData, $key, 'u-1');

        $this->expectException(ChallengeException::class);
        $this->service->finishAuthentication(
            (new ServerRequest('POST', 'https://example.com/'))->withAttribute(Session::class, new Session('sess')),
            AuthenticationResponse::fromArray($badPayload),
        );
    }

    #[Test]
    public function itSupportsRegistrationHelpersAndJson(): void
    {
        $user = $this->provider->retrieveById('u-1');
        self::assertNotNull($user);
        $options = $this->service->registerPasskeyForUser($user);
        self::assertSame('Alice', $options->publicKey['user']['name']);
        self::assertSame('Alice', $options->publicKey['user']['displayName']);

        $key = Authenticator::key(-7);
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-json', 0x5d, 1);
        $payload = Authenticator::registrationResponse('cred-json', $clientData, Authenticator::noneAttestation($authData));

        $registered = $this->service->finishRegistrationFromJson(json_encode($payload, JSON_THROW_ON_ERROR));

        self::assertSame('u-1', $registered->userId);
        self::assertSame(Base64Url::encode('cred-json'), $registered->credentialId);
    }

    #[Test]
    public function itRejectsUnknownCredentialsAndMismatchedUserHandle(): void
    {
        $this->registerCredential('u-1', 'cred-1');
        $key = Authenticator::key(-7);
        $options = $this->service->beginAuthentication('u-1');
        $clientData = Authenticator::clientData('webauthn.get', $options->challenge);
        $authData = Authenticator::authDataAuthentication('example.com', 0x1d, 6);
        $unknownPayload = Authenticator::authenticationResponse('cred-missing', $clientData, $authData, $key, 'u-1');

        try {
            $this->service->finishAuthentication(
                (new ServerRequest('POST', 'https://example.com/'))->withAttribute(Session::class, new Session('sess')),
                AuthenticationResponse::fromArray($unknownPayload),
            );
            self::fail('Expected CredentialNotFoundException.');
        } catch (CredentialNotFoundException) {
            self::addToAssertionCount(1);
        }

        $options = $this->service->beginAuthentication('u-1');
        $clientData = Authenticator::clientData('webauthn.get', $options->challenge);
        $authData = Authenticator::authDataAuthentication('example.com', 0x1d, 7);
        $badHandle = Authenticator::authenticationResponse('cred-1', $clientData, $authData, $key, 'u-2');

        $this->expectException(WebAuthnAuthenticationException::class);
        $this->service->finishAuthentication(
            (new ServerRequest('POST', 'https://example.com/'))->withAttribute(Session::class, new Session('sess')),
            AuthenticationResponse::fromArray($badHandle),
        );
    }

    private function registerCredential(string $userId, string $credentialId): void
    {
        $options = $this->service->beginRegistration($userId, 'alice', 'Alice');
        $key = Authenticator::key(-7);
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', $credentialId, 0x5d, 5);
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            $credentialId,
            $clientData,
            Authenticator::noneAttestation($authData),
        ));
        $this->service->finishRegistration($response);
    }

    private function registerDirectly(string $userId, string $credentialId): \Renesans\WebAuthn\RegisteredCredential
    {
        $options = $this->webauthn->beginRegistration($userId, $userId, ucfirst($userId));
        $key = Authenticator::key(-7);
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', $credentialId, 0x5d, 5);
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            $credentialId,
            $clientData,
            Authenticator::noneAttestation($authData),
        ));

        return $this->webauthn->finishRegistration($response);
    }

    private function authenticationResponse(
        string $challenge,
        string $credentialId,
        TestKey $key,
        int $signCount,
        ?string $userHandle,
    ): AuthenticationResponse {
        $clientData = Authenticator::clientData('webauthn.get', $challenge);
        $authData = Authenticator::authDataAuthentication('example.com', 0x1d, $signCount);
        $payload = Authenticator::authenticationResponse($credentialId, $clientData, $authData, $key, $userHandle);

        return AuthenticationResponse::fromArray($payload);
    }
}
