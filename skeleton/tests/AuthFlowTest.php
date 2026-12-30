<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use App\Http\Middleware\RequestIdMiddleware;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\MiddlewareInterface;
use Renesans\Auth\AuthMiddleware;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Session\SessionMiddleware;
use SQLite3;
use Skeleton\Tests\Support\ApiTestClient;
use Skeleton\Tests\Support\InteractsWithApp;

final class AuthFlowTest extends TestCase
{
    use InteractsWithApp;

    protected function tearDown(): void
    {
        $this->tearDownApp();
    }

    #[Test]
    public function itMigratesUsersAndAuthStorageTables(): void
    {
        $this->bootApp();

        self::assertNotNull($this->databasePath);
        $sqlite = new SQLite3($this->databasePath);
        $result = $sqlite->query("SELECT name FROM sqlite_master WHERE type = 'table'");
        self::assertNotFalse($result);
        $tables = [];

        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            if (is_array($row) && is_string($row['name'] ?? null)) {
                $tables[] = $row['name'];
            }
        }

        $result->finalize();
        $sqlite->close();

        foreach ([
            'users',
            'app_auth_remember_tokens',
            'app_auth_api_tokens',
            'app_auth_password_reset_tokens',
            'app_auth_email_verification_tokens',
            'app_two_factor_users',
            'app_two_factor_recovery_codes',
            'app_two_factor_time_steps',
            'app_webauthn_challenges',
            'app_webauthn_credentials',
        ] as $table) {
            self::assertContains($table, $tables, sprintf('Table %s must exist after migrate.', $table));
        }

        $configured = $this->app()->config('http.middleware', []);
        self::assertSame([
            RequestIdMiddleware::class,
            SecurityHeadersMiddleware::class,
            SessionMiddleware::class,
            RateLimitMiddleware::class,
            AuthMiddleware::class,
            CsrfMiddleware::class,
        ], $configured);

        foreach ($configured as $id) {
            self::assertIsString($id);
            $middleware = $this->app()->get($id);
            self::assertInstanceOf(MiddlewareInterface::class, $middleware);
        }
    }

    #[Test]
    public function itRegistersVerifiesEmailLogsInShowsMeAndLogsOut(): void
    {
        $this->bootApp();
        $client = $this->client();

        $csrfResponse = $client->request('GET', '/auth/csrf');
        self::assertSame(200, $csrfResponse->getStatusCode());
        $csrfPayload = ApiTestClient::decode($csrfResponse);
        self::assertIsString($csrfPayload['csrf_token'] ?? null);
        self::assertNotSame('', $csrfPayload['csrf_token']);
        $setCookie = $csrfResponse->getHeader('Set-Cookie');
        self::assertNotEmpty($setCookie);
        self::assertStringContainsString('renesans_session=', $setCookie[0]);
        self::assertStringContainsString('HttpOnly', $setCookie[0]);
        self::assertStringContainsString('SameSite=Lax', $setCookie[0]);
        self::assertStringNotContainsString('Secure', $setCookie[0]);

        $withoutCsrf = $client->request('POST', '/auth/register', [
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ]);
        self::assertSame(403, $withoutCsrf->getStatusCode());
        self::assertStringContainsString('application/json', $withoutCsrf->getHeaderLine('Content-Type'));
        $csrfFailure = ApiTestClient::decode($withoutCsrf);
        self::assertSame('csrf_failed', $csrfFailure['error'] ?? null);

        $invalid = $client->request('POST', '/auth/register', [
            'name' => 'Alice',
            'email' => 'not-an-email',
            'password' => 'weak',
        ], $client->withCsrf());
        self::assertSame(422, $invalid->getStatusCode());
        $invalidPayload = ApiTestClient::decode($invalid);
        self::assertSame('validation_failed', $invalidPayload['error'] ?? null);
        self::assertIsArray($invalidPayload['details'] ?? null);
        self::assertArrayHasKey('email', $invalidPayload['details']);
        self::assertArrayHasKey('password', $invalidPayload['details']);

        $register = $client->request('POST', '/auth/register', [
            'name' => 'Alice',
            'email' => 'Alice@Example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(201, $register->getStatusCode());
        $registered = ApiTestClient::decode($register);
        self::assertSame(['verification_sent' => true], $registered);
        self::assertArrayNotHasKey('user', $registered);

        $transport = $this->memoryTransport();
        self::assertSame(1, $transport->count());
        $mail = $transport->last();
        self::assertNotNull($mail);
        self::assertSame('Verify your email address', $mail->subject);
        self::assertSame('alice@example.com', $mail->to[0]->email);
        self::assertStringContainsString('http://localhost/verify-email?token=', (string) $mail->textBody);
        $verificationToken = $this->lastMailToken();
        self::assertNotSame('', $verificationToken);

        $guestMe = $client->request('GET', '/auth/me');
        self::assertSame(401, $guestMe->getStatusCode());
        self::assertSame('unauthenticated', ApiTestClient::decode($guestMe)['error'] ?? null);

        $duplicate = $client->request('POST', '/auth/register', [
            'name' => 'Alice 2',
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(201, $duplicate->getStatusCode());
        self::assertSame($registered, ApiTestClient::decode($duplicate));
        self::assertSame(1, $this->memoryTransport()->count());

        $badVerify = $client->request('POST', '/auth/verify-email', ['token' => 'invalid'], $client->withCsrf());
        self::assertSame(400, $badVerify->getStatusCode());
        self::assertSame('invalid_or_expired_token', ApiTestClient::decode($badVerify)['error'] ?? null);

        $verify = $client->request('POST', '/auth/verify-email', ['token' => $verificationToken], $client->withCsrf());
        self::assertSame(200, $verify->getStatusCode());
        $verified = ApiTestClient::decode($verify);
        self::assertSame('email_verified', $verified['status'] ?? null);
        self::assertTrue($verified['user']['email_verified'] ?? false);

        $verifyAgain = $client->request('POST', '/auth/verify-email', ['token' => $verificationToken], $client->withCsrf());
        self::assertSame(400, $verifyAgain->getStatusCode());
        self::assertSame('invalid_or_expired_token', ApiTestClient::decode($verifyAgain)['error'] ?? null);

        $wrongLogin = $client->request('POST', '/auth/login', [
            'email' => 'alice@example.com',
            'password' => 'WrongPass1',
        ], $client->withCsrf());
        self::assertSame(401, $wrongLogin->getStatusCode());
        self::assertSame('invalid_credentials', ApiTestClient::decode($wrongLogin)['error'] ?? null);

        $unknownLogin = $client->request('POST', '/auth/login', [
            'email' => 'unknown@example.com',
            'password' => 'WrongPass1',
        ], $client->withCsrf());
        self::assertSame(401, $unknownLogin->getStatusCode());
        self::assertSame(ApiTestClient::decode($wrongLogin)['error'] ?? null, ApiTestClient::decode($unknownLogin)['error'] ?? null);

        $login = $client->request('POST', '/auth/login', [
            'email' => 'ALICE@example.com',
            'password' => 'Secret123',
            'remember' => false,
        ], $client->withCsrf());
        self::assertSame(200, $login->getStatusCode());
        $loggedIn = ApiTestClient::decode($login);
        self::assertSame('alice@example.com', $loggedIn['user']['email'] ?? null);
        self::assertSame('Alice', $loggedIn['user']['name'] ?? null);
        self::assertTrue($loggedIn['user']['email_verified'] ?? false);
        self::assertSame(['profile.view', 'api-tokens.manage'], $loggedIn['user']['permissions'] ?? null);
        self::assertIsInt($loggedIn['user']['id'] ?? null);
        self::assertNotNull($client->cookie('renesans_session'));
        self::assertStringContainsString('HttpOnly', implode("\n", $login->getHeader('Set-Cookie')));

        $me = $client->request('GET', '/auth/me');
        self::assertSame(200, $me->getStatusCode());
        $mePayload = ApiTestClient::decode($me);
        self::assertSame('alice@example.com', $mePayload['user']['email'] ?? null);
        self::assertSame(['user'], $mePayload['user']['roles'] ?? null);
        self::assertSame('session', $mePayload['auth']['guard'] ?? null);
        self::assertFalse($mePayload['auth']['via_remember'] ?? true);

        $sessionBeforeLogout = $client->cookie('renesans_session');
        $logout = $client->request('POST', '/auth/logout', [], $client->withCsrf());
        self::assertSame(204, $logout->getStatusCode());
        self::assertSame('', (string) $logout->getBody());
        self::assertNotSame($sessionBeforeLogout, $client->cookie('renesans_session'));

        $meAfterLogout = $client->request('GET', '/auth/me');
        self::assertSame(401, $meAfterLogout->getStatusCode());
    }

    #[Test]
    public function itResetsPasswordThroughEmailedToken(): void
    {
        $this->bootApp();
        $client = $this->client();

        $register = $client->request('POST', '/auth/register', [
            'name' => 'Bob',
            'email' => 'bob@example.com',
            'password' => 'OldPassword1',
        ], $client->withCsrf());
        self::assertSame(201, $register->getStatusCode());
        $this->memoryTransport()->clear();

        $forgotUnknown = $client->request('POST', '/auth/forgot-password', ['email' => 'missing@example.com'], $client->withCsrf());
        self::assertSame(202, $forgotUnknown->getStatusCode());
        self::assertSame('reset_link_sent', ApiTestClient::decode($forgotUnknown)['status'] ?? null);
        self::assertSame(0, $this->memoryTransport()->count());

        $invalidEmail = $client->request('POST', '/auth/forgot-password', ['email' => 'bad-email'], $client->withCsrf());
        self::assertSame(422, $invalidEmail->getStatusCode());

        $forgot = $client->request('POST', '/auth/forgot-password', ['email' => 'bob@example.com'], $client->withCsrf());
        self::assertSame(202, $forgot->getStatusCode());
        self::assertSame('reset_link_sent', ApiTestClient::decode($forgot)['status'] ?? null);
        self::assertSame(1, $this->memoryTransport()->count());
        $mail = $this->memoryTransport()->last();
        self::assertNotNull($mail);
        self::assertSame('Reset your password', $mail->subject);
        self::assertStringContainsString('http://localhost/reset-password?token=', (string) $mail->textBody);
        $resetToken = $this->lastMailToken();

        $weak = $client->request('POST', '/auth/reset-password', [
            'token' => $resetToken,
            'password' => 'short',
        ], $client->withCsrf());
        self::assertSame(422, $weak->getStatusCode());
        self::assertSame('validation_failed', ApiTestClient::decode($weak)['error'] ?? null);

        $mismatch = $client->request('POST', '/auth/reset-password', [
            'token' => $resetToken,
            'password' => 'NewPassword1',
            'password_confirmation' => 'DifferentPassword1',
        ], $client->withCsrf());
        self::assertSame(422, $mismatch->getStatusCode());
        self::assertArrayHasKey('password_confirmation', ApiTestClient::decode($mismatch)['details'] ?? []);

        $badToken = $client->request('POST', '/auth/reset-password', [
            'token' => 'invalid-token',
            'password' => 'NewPassword1',
            'password_confirmation' => 'NewPassword1',
        ], $client->withCsrf());
        self::assertSame(400, $badToken->getStatusCode());
        self::assertSame('invalid_or_expired_token', ApiTestClient::decode($badToken)['error'] ?? null);

        $reset = $client->request('POST', '/auth/reset-password', [
            'token' => $resetToken,
            'password' => 'NewPassword1',
            'password_confirmation' => 'NewPassword1',
        ], $client->withCsrf());
        self::assertSame(200, $reset->getStatusCode());
        self::assertSame('password_reset', ApiTestClient::decode($reset)['status'] ?? null);

        $reuse = $client->request('POST', '/auth/reset-password', [
            'token' => $resetToken,
            'password' => 'AnotherPassword1',
        ], $client->withCsrf());
        self::assertSame(400, $reuse->getStatusCode());

        $loginOld = $client->request('POST', '/auth/login', [
            'email' => 'bob@example.com',
            'password' => 'OldPassword1',
        ], $client->withCsrf());
        self::assertSame(401, $loginOld->getStatusCode());

        $loginNew = $client->request('POST', '/auth/login', [
            'email' => 'bob@example.com',
            'password' => 'NewPassword1',
        ], $client->withCsrf());
        self::assertSame(200, $loginNew->getStatusCode());
    }

    #[Test]
    public function passwordResetRevokesSessionsRememberTokensAndApiTokens(): void
    {
        $this->bootApp();
        $client = $this->client();

        $register = $client->request('POST', '/auth/register', [
            'name' => 'Dave',
            'email' => 'dave@example.com',
            'password' => 'OldPassword1',
        ], $client->withCsrf());
        self::assertSame(201, $register->getStatusCode());

        $sessionClient = $this->newClient();
        $login = $sessionClient->request('POST', '/auth/login', [
            'email' => 'dave@example.com',
            'password' => 'OldPassword1',
            'remember' => true,
        ], $sessionClient->withCsrf());
        self::assertSame(200, $login->getStatusCode());
        self::assertNotNull($sessionClient->cookie('renesans_session'));
        self::assertNotNull($sessionClient->cookie('renesans_remember'));
        self::assertSame(200, $sessionClient->request('GET', '/auth/me')->getStatusCode());

        $issued = $sessionClient->request('POST', '/api-tokens', [
            'name' => 'CLI',
            'permissions' => ['profile.view'],
            'expires_in' => 3600,
        ], $sessionClient->withCsrf());
        self::assertSame(201, $issued->getStatusCode());
        $plainToken = ApiTestClient::decode($issued)['token'] ?? null;
        self::assertIsString($plainToken);

        $apiClient = $this->newClient();
        self::assertSame(200, $apiClient->request('GET', '/api/me', null, [
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getStatusCode());

        $rememberClient = $this->newClient();
        $initialRemember = $sessionClient->cookie('renesans_remember');
        self::assertIsString($initialRemember);
        $rememberClient->setCookie('renesans_remember', $initialRemember);
        self::assertSame(200, $rememberClient->request('GET', '/auth/me')->getStatusCode());
        $rotatedRemember = $rememberClient->cookie('renesans_remember');
        self::assertIsString($rotatedRemember);

        $resetClient = $this->newClient();
        $forgot = $resetClient->request('POST', '/auth/forgot-password', [
            'email' => 'dave@example.com',
        ], $resetClient->withCsrf());
        self::assertSame(202, $forgot->getStatusCode());
        $resetToken = $this->lastMailToken();
        self::assertNotSame('', $resetToken);

        $reset = $resetClient->request('POST', '/auth/reset-password', [
            'token' => $resetToken,
            'password' => 'NewPassword1',
            'password_confirmation' => 'NewPassword1',
        ], $resetClient->withCsrf());
        self::assertSame(200, $reset->getStatusCode());
        self::assertSame('password_reset', ApiTestClient::decode($reset)['status'] ?? null);

        self::assertSame(401, $sessionClient->request('GET', '/auth/me')->getStatusCode());

        $replayedRemember = $this->newClient();
        $replayedRemember->setCookie('renesans_remember', $rotatedRemember);
        self::assertSame(401, $replayedRemember->request('GET', '/auth/me')->getStatusCode());

        $revokedApi = $this->newClient();
        self::assertSame(401, $revokedApi->request('GET', '/api/me', null, [
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getStatusCode());

        $oldLogin = $resetClient->request('POST', '/auth/login', [
            'email' => 'dave@example.com',
            'password' => 'OldPassword1',
        ], $resetClient->withCsrf());
        self::assertSame(401, $oldLogin->getStatusCode());

        $newLogin = $resetClient->request('POST', '/auth/login', [
            'email' => 'dave@example.com',
            'password' => 'NewPassword1',
        ], $resetClient->withCsrf());
        self::assertSame(200, $newLogin->getStatusCode());
    }

    #[Test]
    public function itSupportsRememberMeCookieRotationAndLogoutRevocation(): void
    {
        $this->bootApp();
        $client = $this->client();

        $register = $client->request('POST', '/auth/register', [
            'name' => 'Carol',
            'email' => 'carol@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(201, $register->getStatusCode());

        $login = $client->request('POST', '/auth/login', [
            'email' => 'carol@example.com',
            'password' => 'Secret123',
            'remember' => true,
        ], $client->withCsrf());
        self::assertSame(200, $login->getStatusCode());
        $rememberValue = $client->cookie('renesans_remember');
        self::assertIsString($rememberValue);
        self::assertStringContainsString(':', $rememberValue);
        self::assertStringContainsString('renesans_remember=', implode("\n", $login->getHeader('Set-Cookie')));

        $rememberClient = $this->newClient();
        $rememberClient->setCookie('renesans_remember', $rememberValue);
        $first = $rememberClient->request('GET', '/auth/me');
        self::assertSame(200, $first->getStatusCode());
        $firstPayload = ApiTestClient::decode($first);
        self::assertSame('carol@example.com', $firstPayload['user']['email'] ?? null);
        self::assertSame('session', $firstPayload['auth']['guard'] ?? null);
        self::assertTrue($firstPayload['auth']['via_remember'] ?? false);
        self::assertNotNull($rememberClient->cookie('renesans_session'));
        $rotatedRemember = $rememberClient->cookie('renesans_remember');
        self::assertIsString($rotatedRemember);
        self::assertNotSame($rememberValue, $rotatedRemember);

        $second = $rememberClient->request('GET', '/auth/me');
        self::assertSame(200, $second->getStatusCode());
        $secondPayload = ApiTestClient::decode($second);
        self::assertFalse($secondPayload['auth']['via_remember'] ?? true);

        $logout = $rememberClient->request('POST', '/auth/logout', [], $rememberClient->withCsrf());
        self::assertSame(204, $logout->getStatusCode());
        self::assertNull($rememberClient->cookie('renesans_remember'));
        self::assertSame(401, $rememberClient->request('GET', '/auth/me')->getStatusCode());

        $revokedClient = $this->newClient();
        $revokedClient->setCookie('renesans_remember', $rotatedRemember);
        $afterLogout = $revokedClient->request('GET', '/auth/me');
        self::assertSame(401, $afterLogout->getStatusCode());
    }

    #[Test]
    public function itRateLimitsLoginAttemptsPerIp(): void
    {
        $this->bootApp();
        $client = $this->client();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $response = $client->request('POST', '/auth/login', [
                'email' => 'nobody@example.com',
                'password' => 'WrongPassword1',
            ], $client->withCsrf());
            self::assertSame(401, $response->getStatusCode(), 'Attempt ' . $attempt . ' should be rejected with 401.');
        }

        $limited = $client->request('POST', '/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'WrongPassword1',
        ], $client->withCsrf());
        self::assertSame(429, $limited->getStatusCode());
        self::assertSame('rate_limited', ApiTestClient::decode($limited)['error'] ?? null);
        self::assertStringContainsString('application/json', $limited->getHeaderLine('Content-Type'));
        self::assertSame('5', $limited->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $limited->getHeaderLine('RateLimit-Remaining'));
        self::assertGreaterThan(0, (int) $limited->getHeaderLine('Retry-After'));

        $otherIp = $client->request('POST', '/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'WrongPassword1',
        ], $client->withCsrf(), '10.0.0.25');
        self::assertSame(401, $otherIp->getStatusCode());
    }

    #[Test]
    public function itAcceptsCsrfTokenFromFormBody(): void
    {
        $this->bootApp();
        $client = $this->client();
        $token = $client->csrfToken();
        $body = http_build_query([
            '_token' => $token,
            'email' => 'nobody@example.com',
            'password' => 'WrongPassword1',
        ]);

        $response = $client->requestRaw('POST', '/auth/login', $body, [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('invalid_credentials', ApiTestClient::decode($response)['error'] ?? null);

        $missing = $client->requestRaw('POST', '/auth/login', http_build_query([
            'email' => 'nobody@example.com',
            'password' => 'WrongPassword1',
        ]), [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]);
        self::assertSame(403, $missing->getStatusCode());
    }
}
