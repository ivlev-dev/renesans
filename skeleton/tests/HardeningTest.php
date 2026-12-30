<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use App\Http\Middleware\RequestIdMiddleware;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\TwoFactor\Base32;
use Renesans\TwoFactor\Totp;
use Renesans\WebAuthn\CredentialStoreInterface;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\Tests\Support\Authenticator;
use Renesans\WebAuthn\WebAuthnManager;
use Skeleton\Tests\Support\ApiTestClient;
use Skeleton\Tests\Support\InteractsWithApp;

final class HardeningTest extends TestCase
{
    use InteractsWithApp;

    protected function tearDown(): void
    {
        $this->tearDownApp();
    }

    #[Test]
    public function configDefaultsAreSecureForTokensLimitsLogsAndWebAuthn(): void
    {
        $configDir = \dirname(__DIR__) . '/config';
        $auth = Config::fromFile($configDir . '/auth.php', new Env([]))->get('');
        self::assertIsArray($auth);
        $tokens = $auth['api_tokens'] ?? null;
        self::assertIsArray($tokens);
        self::assertSame(2592000, $tokens['default_ttl'] ?? null);
        $limits = $auth['rate_limits'] ?? null;
        self::assertIsArray($limits);
        $store = $limits['store'] ?? null;
        self::assertIsArray($store);
        self::assertSame('database', $store['driver'] ?? null);
        $webauthn = $auth['webauthn'] ?? null;
        self::assertIsArray($webauthn);
        self::assertSame('required', $webauthn['user_verification'] ?? null);

        $devAuth = Config::fromFile($configDir . '/auth.php', new Env(['APP_ENV' => 'development']))->get('');
        self::assertIsArray($devAuth);
        self::assertSame('memory', $devAuth['rate_limits']['store'] ?? null);

        $logging = Config::fromFile($configDir . '/logging.php', new Env([]))->get('');
        self::assertIsArray($logging);
        self::assertSame('info', $logging['level'] ?? null);
        self::assertSame('info', $logging['handlers'][0]['level'] ?? null);

        $devLogging = Config::fromFile($configDir . '/logging.php', new Env(['APP_ENV' => 'development']))->get('');
        self::assertIsArray($devLogging);
        self::assertSame('debug', $devLogging['level'] ?? null);
    }

    #[Test]
    public function requestIdMiddlewareRejectsUnsafeAndOversizedClientIds(): void
    {
        $middleware = new RequestIdMiddleware();
        $captured = null;
        $handler = new class ($captured) implements RequestHandlerInterface {
            public function __construct(private mixed &$captured)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->captured = $request->getAttribute('request_id');

                return new Response(200, [], 'ok');
            }
        };

        $valid = $middleware->process(new ServerRequest('GET', 'http://localhost/', ['X-Request-Id' => 'trace_1.2-3']), $handler);
        self::assertSame('trace_1.2-3', $valid->getHeaderLine('X-Request-Id'));
        self::assertSame('trace_1.2-3', $captured);

        foreach (['bad id!', \str_repeat('a', 129), 'line break', '<script>'] as $invalid) {
            $response = $middleware->process(new ServerRequest('GET', 'http://localhost/', ['X-Request-Id' => $invalid]), $handler);
            $generated = $response->getHeaderLine('X-Request-Id');
            self::assertNotSame($invalid, $generated);
            self::assertMatchesRegularExpression('/^[A-Za-z0-9._-]{1,128}$/D', $generated);
            self::assertSame($generated, $captured);
        }
    }

    #[Test]
    public function apiTokenWithoutExpiresInGetsFiniteDefaultTtl(): void
    {
        $this->bootApp();
        $client = $this->client();
        self::assertSame(201, $client->request('POST', '/auth/register', [
            'name' => 'Default TTL',
            'email' => 'ttl@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf())->getStatusCode());
        self::assertSame(200, $client->request('POST', '/auth/login', [
            'email' => 'ttl@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf())->getStatusCode());

        $issue = $client->request('POST', '/api-tokens', ['name' => 'Default'], $client->withCsrf());
        self::assertSame(201, $issue->getStatusCode());
        $payload = ApiTestClient::decode($issue);
        $token = $payload['api_token'] ?? null;
        self::assertIsArray($token);
        self::assertIsString($token['expires_at'] ?? null);
    }

    #[Test]
    public function twoFactorConfirmRefusesWhenPendingSessionRecoveryCodesAreLost(): void
    {
        $this->bootApp();
        $client = $this->client();
        self::assertSame(201, $client->request('POST', '/auth/register', [
            'name' => 'Lost Session',
            'email' => 'lost@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf())->getStatusCode());
        self::assertSame(200, $client->request('POST', '/auth/login', [
            'email' => 'lost@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf())->getStatusCode());
        $enroll = $client->request('POST', '/auth/2fa/enroll', [], $client->withCsrf());
        self::assertSame(200, $enroll->getStatusCode());
        $enrollPayload = ApiTestClient::decode($enroll);
        $secret = Base32::decode((string) ($enrollPayload['secret'] ?? ''));
        $totp = new Totp();
        $step = \intdiv(\time(), 30);
        $code = $totp->code($secret, $step);

        $newSession = $this->newClient();
        self::assertSame(200, $newSession->request('POST', '/auth/login', [
            'email' => 'lost@example.com',
            'password' => 'Secret123',
        ], $newSession->withCsrf())->getStatusCode());
        $confirm = $newSession->request('POST', '/auth/2fa/confirm', ['code' => $code], $newSession->withCsrf());
        self::assertSame(409, $confirm->getStatusCode());
        self::assertSame('pending_enrollment_session_required', ApiTestClient::decode($confirm)['error'] ?? null);

        $reloginClient = $this->newClient();
        $relogin = $reloginClient->request('POST', '/auth/login', [
            'email' => 'lost@example.com',
            'password' => 'Secret123',
        ], $reloginClient->withCsrf());
        self::assertNotSame(202, $relogin->getStatusCode());
    }

    #[Test]
    public function passkeyRegistrationBindsChallengeToAuthenticatedUserAndHidesErrors(): void
    {
        $app = $this->bootApp();
        $client = $this->client();
        self::assertSame(201, $client->request('POST', '/auth/register', [
            'name' => 'Passkey Owner',
            'email' => 'owner@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf())->getStatusCode());
        self::assertSame(200, $client->request('POST', '/auth/login', [
            'email' => 'owner@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf())->getStatusCode());

        $manager = $app->get(WebAuthnManager::class);
        self::assertInstanceOf(WebAuthnManager::class, $manager);
        $foreignOptions = \Renesans\Database\CoroutineRunner::run(
            static fn () => $manager->beginRegistration('other-user', 'other', 'Other'),
            $app->getLoop(),
        );
        $key = Authenticator::key(-7);
        $clientData = Authenticator::clientData('webauthn.create', $foreignOptions->challenge, 'https://example.com');
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'foreign-cred');

        $foreign = $client->request('POST', '/auth/passkeys/register/verify', [
            'response' => Authenticator::registrationResponse(
                'foreign-cred',
                $clientData,
                Authenticator::noneAttestation($authData),
                ['internal'],
            ),
        ], $client->withCsrf());
        self::assertSame(400, $foreign->getStatusCode());
        $foreignPayload = ApiTestClient::decode($foreign);
        self::assertSame('Passkey registration failed.', $foreignPayload['message'] ?? null);
        $credentials = $app->get(CredentialStoreInterface::class);
        self::assertInstanceOf(CredentialStoreInterface::class, $credentials);
        self::assertNull(\Renesans\Database\CoroutineRunner::run(
            static fn () => $credentials->findByCredentialId(Base64Url::encode('foreign-cred')),
            $app->getLoop(),
        ));

        $optionsResponse = $client->request('POST', '/auth/passkeys/register/options', [], $client->withCsrf());
        self::assertSame(200, $optionsResponse->getStatusCode());
        $options = ApiTestClient::decode($optionsResponse);
        $challenge = (string) ($options['challenge'] ?? '');
        $ownClientData = Authenticator::clientData('webauthn.create', $challenge, 'https://example.com');
        $ownAuthData = Authenticator::authDataRegistration($key, 'example.com', 'own-cred', 0x5d, 1);
        $ownResponse = $client->request('POST', '/auth/passkeys/register/verify', [
            'response' => Authenticator::registrationResponse(
                'own-cred',
                $ownClientData,
                Authenticator::noneAttestation($ownAuthData),
                ['internal'],
            ),
        ], $client->withCsrf());
        self::assertSame(201, $ownResponse->getStatusCode());

        $duplicateOptions = ApiTestClient::decode(
            $client->request('POST', '/auth/passkeys/register/options', [], $client->withCsrf()),
        );
        $duplicateClientData = Authenticator::clientData(
            'webauthn.create',
            (string) ($duplicateOptions['challenge'] ?? ''),
            'https://example.com',
        );
        $duplicate = $client->request('POST', '/auth/passkeys/register/verify', [
            'response' => Authenticator::registrationResponse(
                'own-cred',
                $duplicateClientData,
                Authenticator::noneAttestation($ownAuthData),
                ['internal'],
            ),
        ], $client->withCsrf());
        self::assertSame(400, $duplicate->getStatusCode());
        $duplicatePayload = ApiTestClient::decode($duplicate);
        self::assertSame('Passkey registration failed.', $duplicatePayload['message'] ?? null);
        self::assertStringNotContainsString('already registered', \strtolower((string) ($duplicatePayload['message'] ?? '')));
    }

    #[Test]
    public function passkeyLoginRequiresUserVerification(): void
    {
        $app = $this->bootApp();
        $client = $this->client();
        self::assertSame(201, $client->request('POST', '/auth/register', [
            'name' => 'UV User',
            'email' => 'uv@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf())->getStatusCode());
        self::assertSame(200, $client->request('POST', '/auth/login', [
            'email' => 'uv@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf())->getStatusCode());
        $key = Authenticator::key(-7);
        $options = ApiTestClient::decode(
            $client->request('POST', '/auth/passkeys/register/options', [], $client->withCsrf()),
        );
        $challenge = (string) ($options['challenge'] ?? '');
        $clientData = Authenticator::clientData('webauthn.create', $challenge, 'https://example.com');
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'uv-cred', 0x5d, 1);
        self::assertSame(201, $client->request('POST', '/auth/passkeys/register/verify', [
            'response' => Authenticator::registrationResponse(
                'uv-cred',
                $clientData,
                Authenticator::noneAttestation($authData),
                ['internal'],
            ),
        ], $client->withCsrf())->getStatusCode());
        self::assertSame(204, $client->request('POST', '/auth/logout', [], $client->withCsrf())->getStatusCode());

        $guest = $this->newClient();
        $loginOptions = ApiTestClient::decode(
            $guest->request('POST', '/auth/passkeys/login/options', ['email' => 'uv@example.com'], $guest->withCsrf()),
        );
        $assertionClientData = Authenticator::clientData(
            'webauthn.get',
            (string) ($loginOptions['challenge'] ?? ''),
            'https://example.com',
        );
        $upOnlyAuthData = Authenticator::authDataAuthentication('example.com', 0x01, 2);
        $payload = Authenticator::authenticationResponse(
            'uv-cred',
            $assertionClientData,
            $upOnlyAuthData,
            $key,
        );
        $result = $guest->request('POST', '/auth/passkeys/login/verify', $payload, $guest->withCsrf());
        self::assertSame(401, $result->getStatusCode());
        self::assertSame('passkey_authentication_failed', ApiTestClient::decode($result)['error'] ?? null);
    }
}
