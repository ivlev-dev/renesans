<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\TwoFactor\Base32;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpAlgorithm;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\Tests\Support\Authenticator;
use Skeleton\Tests\Support\ApiTestClient;
use Skeleton\Tests\Support\InteractsWithApp;

final class TwoFactorPasskeyTest extends TestCase
{
    use InteractsWithApp;

    protected function tearDown(): void
    {
        $this->tearDownApp();
    }

    #[Test]
    public function itEnrollsConfirmsLogsInWithTotpAndRecoveryCodeAndDisablesTwoFactor(): void
    {
        $this->bootApp();
        $client = $this->client();

        $register = $client->request('POST', '/auth/register', [
            'name' => 'Dana',
            'email' => 'dana@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(201, $register->getStatusCode());

        $login = $client->request('POST', '/auth/login', [
            'email' => 'dana@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(200, $login->getStatusCode());

        $enroll = $client->request('POST', '/auth/2fa/enroll', [], $client->withCsrf());
        self::assertSame(200, $enroll->getStatusCode());
        $enrollPayload = ApiTestClient::decode($enroll);
        self::assertIsString($enrollPayload['secret'] ?? null);
        self::assertIsString($enrollPayload['provisioning_uri'] ?? null);
        self::assertStringStartsWith('otpauth://totp/', $enrollPayload['provisioning_uri']);
        self::assertSame($enrollPayload['provisioning_uri'], $enrollPayload['otpauth_uri'] ?? null);
        self::assertArrayNotHasKey('recovery_codes', $enrollPayload);

        $secretBytes = Base32::decode($enrollPayload['secret']);
        $totp = new Totp(TotpAlgorithm::Sha1, 6, 30);
        $baseStep = intdiv(time(), 30);
        $codeAt = static fn (int $offset): string => $totp->code($secretBytes, $baseStep + $offset);

        $invalidCode = $codeAt(3) === '000000' ? '000001' : '000000';
        $badConfirm = $client->request('POST', '/auth/2fa/confirm', ['code' => $invalidCode], $client->withCsrf());
        self::assertSame(422, $badConfirm->getStatusCode());
        self::assertSame('invalid_code', ApiTestClient::decode($badConfirm)['error'] ?? null);

        $confirm = $client->request('POST', '/auth/2fa/confirm', ['code' => $codeAt(3)], $client->withCsrf());
        self::assertSame(200, $confirm->getStatusCode());
        $confirmPayload = ApiTestClient::decode($confirm);
        self::assertTrue($confirmPayload['enabled'] ?? false);
        self::assertIsArray($confirmPayload['recovery_codes'] ?? null);
        self::assertCount(10, $confirmPayload['recovery_codes']);
        $recoveryCodes = $confirmPayload['recovery_codes'];
        self::assertIsString($recoveryCodes[0] ?? null);

        $logout = $client->request('POST', '/auth/logout', [], $client->withCsrf());
        self::assertSame(204, $logout->getStatusCode());

        $challengeLogin = $client->request('POST', '/auth/login', [
            'email' => 'dana@example.com',
            'password' => 'Secret123',
            'remember' => true,
        ], $client->withCsrf());
        self::assertSame(202, $challengeLogin->getStatusCode());
        self::assertSame('2fa_required', ApiTestClient::decode($challengeLogin)['status'] ?? null);
        $guestAfterChallenge = $client->request('GET', '/auth/me');
        self::assertSame(401, $guestAfterChallenge->getStatusCode());

        $wrongVerify = $client->request('POST', '/auth/two-factor/verify', ['code' => $invalidCode], $client->withCsrf());
        self::assertSame(401, $wrongVerify->getStatusCode());
        self::assertSame('invalid_code', ApiTestClient::decode($wrongVerify)['error'] ?? null);

        $verify = $client->request('POST', '/auth/two-factor/verify', ['code' => $codeAt(4)], $client->withCsrf());
        self::assertSame(200, $verify->getStatusCode());
        $verified = ApiTestClient::decode($verify);
        self::assertSame('dana@example.com', $verified['user']['email'] ?? null);
        self::assertNotNull($client->cookie('renesans_remember'));
        self::assertSame(200, $client->request('GET', '/auth/me')->getStatusCode());

        self::assertSame(204, $client->request('POST', '/auth/logout', [], $client->withCsrf())->getStatusCode());

        $recoveryLogin = $client->request('POST', '/auth/login', [
            'email' => 'dana@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(202, $recoveryLogin->getStatusCode());
        $recoveryVerify = $client->request('POST', '/auth/two-factor/verify', [
            'code' => $recoveryCodes[0],
        ], $client->withCsrf());
        self::assertSame(200, $recoveryVerify->getStatusCode());
        self::assertSame(204, $client->request('POST', '/auth/logout', [], $client->withCsrf())->getStatusCode());

        $reuseLogin = $client->request('POST', '/auth/login', [
            'email' => 'dana@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(202, $reuseLogin->getStatusCode());
        $reuseVerify = $client->request('POST', '/auth/two-factor/verify', [
            'code' => $recoveryCodes[0],
        ], $client->withCsrf());
        self::assertSame(401, $reuseVerify->getStatusCode());
        $totpVerify = $client->request('POST', '/auth/two-factor/verify', ['code' => $codeAt(5)], $client->withCsrf());
        self::assertSame(200, $totpVerify->getStatusCode());

        $disable = $client->request('POST', '/auth/2fa/disable', ['code' => $codeAt(6)], $client->withCsrf());
        self::assertSame(200, $disable->getStatusCode());
        self::assertFalse(ApiTestClient::decode($disable)['enabled'] ?? true);
        self::assertSame(204, $client->request('POST', '/auth/logout', [], $client->withCsrf())->getStatusCode());

        $directLogin = $client->request('POST', '/auth/login', [
            'email' => 'dana@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(200, $directLogin->getStatusCode());
        self::assertSame('dana@example.com', ApiTestClient::decode($directLogin)['user']['email'] ?? null);

        $noPendingClient = $this->newClient();
        $noPending = $noPendingClient->request('POST', '/auth/two-factor/verify', ['code' => '123456'], $noPendingClient->withCsrf());
        self::assertSame(400, $noPending->getStatusCode());
        self::assertSame('no_pending_challenge', ApiTestClient::decode($noPending)['error'] ?? null);
    }

    #[Test]
    public function itRegistersPasskeyAuthenticatesWithItAndRejectsInvalidSignature(): void
    {
        $this->bootApp();
        $client = $this->client();

        $register = $client->request('POST', '/auth/register', [
            'name' => 'Eve',
            'email' => 'eve@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(201, $register->getStatusCode());
        $login = $client->request('POST', '/auth/login', [
            'email' => 'eve@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(200, $login->getStatusCode());
        $userId = (string) (ApiTestClient::decode($login)['user']['id'] ?? '');
        self::assertNotSame('', $userId);

        $optionsResponse = $client->request('POST', '/auth/passkeys/register/options', [], $client->withCsrf());
        self::assertSame(200, $optionsResponse->getStatusCode());
        $options = ApiTestClient::decode($optionsResponse);
        self::assertIsString($options['challenge'] ?? null);
        self::assertIsArray($options['publicKey'] ?? null);
        self::assertSame('example.com', $options['publicKey']['rp']['id'] ?? null);
        $challenge = (string) $options['challenge'];

        $key = Authenticator::key(-7);
        $clientData = Authenticator::clientData('webauthn.create', $challenge, 'https://example.com');
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-1', 0x5d, 5);
        $registrationPayload = Authenticator::registrationResponse(
            'cred-1',
            $clientData,
            Authenticator::noneAttestation($authData),
            ['internal'],
        );

        $verifyRegistration = $client->request('POST', '/auth/passkeys/register/verify', [
            'response' => $registrationPayload,
        ], $client->withCsrf());
        self::assertSame(201, $verifyRegistration->getStatusCode());
        $registered = ApiTestClient::decode($verifyRegistration);
        self::assertSame(Base64Url::encode('cred-1'), $registered['credential_id'] ?? null);
        self::assertSame($userId, (string) ($registered['user_id'] ?? ''));

        self::assertSame(204, $client->request('POST', '/auth/logout', [], $client->withCsrf())->getStatusCode());

        $guest = $this->newClient();
        $loginOptionsResponse = $guest->request('POST', '/auth/passkeys/login/options', [
            'email' => 'eve@example.com',
        ], $guest->withCsrf());
        self::assertSame(200, $loginOptionsResponse->getStatusCode());
        $loginOptions = ApiTestClient::decode($loginOptionsResponse);
        self::assertIsString($loginOptions['challenge'] ?? null);
        self::assertSame([
            ['type' => 'public-key', 'id' => Base64Url::encode('cred-1')],
        ], $loginOptions['publicKey']['allowCredentials'] ?? null);

        $assertionClientData = Authenticator::clientData('webauthn.get', (string) $loginOptions['challenge'], 'https://example.com');
        $assertionAuthData = Authenticator::authDataAuthentication('example.com', 0x1d, 6);
        $assertionPayload = Authenticator::authenticationResponse(
            'cred-1',
            $assertionClientData,
            $assertionAuthData,
            $key,
            $userId,
        );

        $loginVerify = $guest->request('POST', '/auth/passkeys/login/verify', array_merge($assertionPayload, [
            'remember' => true,
        ]), $guest->withCsrf());
        self::assertSame(200, $loginVerify->getStatusCode());
        $loginPayload = ApiTestClient::decode($loginVerify);
        self::assertSame('eve@example.com', $loginPayload['user']['email'] ?? null);
        self::assertTrue($loginPayload['remember'] ?? false);
        self::assertNotNull($guest->cookie('renesans_session'));
        self::assertNotNull($guest->cookie('renesans_remember'));
        $me = $guest->request('GET', '/auth/me');
        self::assertSame(200, $me->getStatusCode());
        self::assertSame('session', ApiTestClient::decode($me)['auth']['guard'] ?? null);

        $discoverable = $this->newClient();
        $discoverableOptionsResponse = $discoverable->request('POST', '/auth/passkeys/login/options', [], $discoverable->withCsrf());
        self::assertSame(200, $discoverableOptionsResponse->getStatusCode());
        $discoverableOptions = ApiTestClient::decode($discoverableOptionsResponse);
        self::assertSame([], $discoverableOptions['publicKey']['allowCredentials'] ?? null);

        $discoverableClientData = Authenticator::clientData(
            'webauthn.get',
            (string) $discoverableOptions['challenge'],
            'https://example.com',
        );
        $discoverableAuthData = Authenticator::authDataAuthentication('example.com', 0x1d, 7);
        $discoverablePayload = Authenticator::authenticationResponse(
            'cred-1',
            $discoverableClientData,
            $discoverableAuthData,
            $key,
            $userId,
        );
        $discoverableVerify = $discoverable->request(
            'POST',
            '/auth/passkeys/login/verify',
            $discoverablePayload,
            $discoverable->withCsrf(),
        );
        self::assertSame(200, $discoverableVerify->getStatusCode());
        self::assertSame('eve@example.com', ApiTestClient::decode($discoverableVerify)['user']['email'] ?? null);

        $invalid = $this->newClient();
        $invalidOptionsResponse = $invalid->request('POST', '/auth/passkeys/login/options', [
            'email' => 'eve@example.com',
        ], $invalid->withCsrf());
        self::assertSame(200, $invalidOptionsResponse->getStatusCode());
        $invalidOptions = ApiTestClient::decode($invalidOptionsResponse);
        $invalidClientData = Authenticator::clientData(
            'webauthn.get',
            (string) $invalidOptions['challenge'],
            'https://example.com',
        );
        $invalidAuthData = Authenticator::authDataAuthentication('example.com', 0x1d, 8);
        $invalidPayload = Authenticator::authenticationResponse(
            'cred-1',
            $invalidClientData,
            $invalidAuthData,
            $key,
            $userId,
        );
        $invalidPayload['signature'] = Base64Url::encode(str_repeat("\x00", 64));
        $invalidVerify = $invalid->request('POST', '/auth/passkeys/login/verify', $invalidPayload, $invalid->withCsrf());
        self::assertSame(401, $invalidVerify->getStatusCode());
        self::assertSame('passkey_authentication_failed', ApiTestClient::decode($invalidVerify)['error'] ?? null);

        $unknownEmail = $this->newClient();
        $unknownOptions = $unknownEmail->request('POST', '/auth/passkeys/login/options', [
            'email' => 'missing@example.com',
        ], $unknownEmail->withCsrf());
        self::assertSame(200, $unknownOptions->getStatusCode());
        $unknownOptionsPayload = ApiTestClient::decode($unknownOptions);
        self::assertIsString($unknownOptionsPayload['challenge'] ?? null);
        self::assertSame([], $unknownOptionsPayload['publicKey']['allowCredentials'] ?? null);
    }
}
