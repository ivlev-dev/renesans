<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebAuthn\AuthenticationException;
use Renesans\WebAuthn\AuthenticationResponse;
use Renesans\WebAuthn\AuthenticatedCredential;
use Renesans\WebAuthn\CborEncoder;
use Renesans\WebAuthn\ChallengeData;
use Renesans\WebAuthn\ChallengeException;
use Renesans\WebAuthn\Credential;
use Renesans\WebAuthn\CredentialCloneDetectedException;
use Renesans\WebAuthn\CredentialNotFoundException;
use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\InvalidAuthenticatorDataException;
use Renesans\WebAuthn\InvalidClientDataException;
use Renesans\WebAuthn\RegistrationResponse;
use Renesans\WebAuthn\Tests\Support\Authenticator;
use Renesans\WebAuthn\Tests\Support\TestKey;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;

final class AuthenticationTest extends TestCase
{
    private InMemoryCredentialStore $credentialStore;

    private InMemoryChallengeStore $challengeStore;

    private WebAuthnOptions $options;

    private WebAuthnManager $manager;

    protected function setUp(): void
    {
        $clock = static fn (): int => 1700000000;
        $this->credentialStore = new InMemoryCredentialStore($clock);
        $this->challengeStore = new InMemoryChallengeStore($clock);
        $this->options = new WebAuthnOptions(
            rpId: 'example.com',
            rpName: 'Example RP',
            allowedOrigins: ['https://example.com', 'http://localhost:5173'],
            timeout: 60000,
            clock: $clock,
        );
        $this->manager = new WebAuthnManager($this->options, $this->credentialStore, $this->challengeStore);
    }

    #[Test]
    public function beginAuthenticationForKnownUserListsOwnedCredentials(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');
        $this->registerCredential('user-1', $key, 'cred-2');
        $this->registerCredential('user-2', $key, 'cred-3');

        $options = $this->manager->beginAuthentication('user-1');
        $array = $options->toArray();

        self::assertSame($options->challenge, $array['challenge']);
        self::assertSame($options->publicKey, $array['publicKey']);
        self::assertSame($array, json_decode($options->toJson(), true, 32, JSON_THROW_ON_ERROR));
        self::assertSame('example.com', $options->publicKey['rpId']);
        self::assertSame(60000, $options->publicKey['timeout']);
        self::assertSame('preferred', $options->publicKey['userVerification']);
        self::assertSame([
            ['type' => 'public-key', 'id' => Base64Url::encode('cred-1')],
            ['type' => 'public-key', 'id' => Base64Url::encode('cred-2')],
        ], $options->publicKey['allowCredentials']);
        self::assertSame(32, strlen(Base64Url::decode($options->challenge)));

        $data = $this->challengeStore->consume($options->challenge, 1700000000);
        self::assertInstanceOf(ChallengeData::class, $data);
        self::assertSame('authentication', $data->type);
        self::assertSame('user-1', $data->userId);
        self::assertSame([Base64Url::encode('cred-1'), Base64Url::encode('cred-2')], $data->allowCredentials);
        self::assertSame('example.com', $data->rpId);
    }

    #[Test]
    public function beginAuthenticationInterpretsAllowCredentialListsAndDiscoverableMode(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');
        $this->registerCredential('user-2', $key, 'cred-2');
        $cred1 = Base64Url::encode('cred-1');
        $cred2 = Base64Url::encode('cred-2');

        $intersected = $this->manager->beginAuthentication('user-1', [$cred1, $cred2]);
        self::assertSame([
            ['type' => 'public-key', 'id' => $cred1],
        ], $intersected->publicKey['allowCredentials']);
        $intersectedData = $this->challengeStore->consume($intersected->challenge, 1700000000);
        self::assertSame([$cred1], $intersectedData?->allowCredentials);

        $emptyOwned = $this->manager->beginAuthentication('user-without-credentials', [$cred1]);
        self::assertSame([], $emptyOwned->publicKey['allowCredentials']);
        $emptyData = $this->challengeStore->consume($emptyOwned->challenge, 1700000000);
        self::assertInstanceOf(ChallengeData::class, $emptyData);
        self::assertSame([], $emptyData->allowCredentials);
        self::assertSame('user-without-credentials', $emptyData->userId);

        $explicit = $this->manager->beginAuthentication(null, [$cred2]);
        self::assertSame([
            ['type' => 'public-key', 'id' => $cred2],
        ], $explicit->publicKey['allowCredentials']);
        $explicitData = $this->challengeStore->consume($explicit->challenge, 1700000000);
        self::assertNull($explicitData?->userId);
        self::assertSame([$cred2], $explicitData?->allowCredentials);

        $discoverable = $this->manager->beginAuthentication();
        self::assertSame([], $discoverable->publicKey['allowCredentials']);
        $discoverableData = $this->challengeStore->consume($discoverable->challenge, 1700000000);
        self::assertNull($discoverableData?->userId);
        self::assertNull($discoverableData?->allowCredentials);

        $emptyRequested = $this->manager->beginAuthentication(null, []);
        self::assertSame([], $emptyRequested->publicKey['allowCredentials']);
        $emptyRequestedData = $this->challengeStore->consume($emptyRequested->challenge, 1700000000);
        self::assertNull($emptyRequestedData?->allowCredentials);
    }

    #[Test]
    public function beginAuthenticationValidatesInput(): void
    {
        foreach ([
            fn () => $this->manager->beginAuthentication(''),
            fn () => $this->manager->beginAuthentication('user-1', ['bad id!']),
            fn () => $this->manager->beginAuthentication(null, ['AB']),
        ] as $call) {
            try {
                $call();
                self::fail('Invalid authentication input was accepted.');
            } catch (\InvalidArgumentException|AuthenticationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function authenticationHappyPathUpdatesSignCountAndRejectsReplay(): void
    {
        $key = Authenticator::key(-7);
        $credential = $this->registerCredential('user-1', $key, 'cred-1', 5);
        self::assertSame(5, $credential->signCount);

        $options = $this->manager->beginAuthentication('user-1');
        $payload = $this->authPayload(
            'cred-1',
            $options->challenge,
            $key,
            userHandle: 'user-1',
            signCount: 6,
            flags: 0x1d,
        );
        $response = AuthenticationResponse::fromArray($payload);

        $result = $this->manager->finishAuthentication($response);

        self::assertInstanceOf(AuthenticatedCredential::class, $result);
        self::assertSame('user-1', $result->userId);
        self::assertSame(6, $result->newSignCount);
        self::assertSame(6, $result->credential->signCount);
        self::assertSame(1700000000, $result->credential->updatedAt);
        self::assertSame($credential->createdAt, $result->credential->createdAt);
        self::assertTrue($result->userVerified);
        self::assertTrue($result->backupEligible);
        self::assertTrue($result->backupState);

        $stored = $this->credentialStore->findByCredentialId(Base64Url::encode('cred-1'));
        self::assertNotNull($stored);
        self::assertSame(6, $stored->signCount);

        $this->expectException(ChallengeException::class);
        $this->manager->finishAuthentication($response);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function algorithmProvider(): array
    {
        return [
            'ES256' => [-7],
            'ES384' => [-35],
            'ES512' => [-36],
            'EdDSA' => [-8],
            'RS256' => [-257],
        ];
    }

    #[Test]
    #[DataProvider('algorithmProvider')]
    public function authenticationWorksForSupportedAlgorithms(int $alg): void
    {
        $key = Authenticator::key($alg);
        $userId = 'user-alg-' . $alg;
        $credentialId = 'cred-alg-' . $alg;
        $this->registerCredential($userId, $key, $credentialId);

        $options = $this->manager->beginAuthentication($userId);
        $payload = $this->authPayload($credentialId, $options->challenge, $key, signCount: 3);
        $result = $this->manager->finishAuthentication(AuthenticationResponse::fromArray($payload));

        self::assertSame($userId, $result->userId);
        self::assertSame(3, $result->newSignCount);
        self::assertSame($userId, $result->credential->userId);
        self::assertFalse($result->backupEligible);
        self::assertFalse($result->backupState);
    }

    #[Test]
    public function authenticationRejectsWrongOriginTypeCrossOriginAndMalformedClientData(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');

        $cases = [
            ['https://evil.com', 'webauthn.get', false],
            ['http://example.com', 'webauthn.get', false],
            ['https://example.com', 'webauthn.create', false],
            ['https://example.com', 'webauthn.get', true],
        ];

        foreach ($cases as [$origin, $type, $crossOrigin]) {
            $options = $this->manager->beginAuthentication('user-1');
            $payload = $this->authPayload(
                'cred-1',
                $options->challenge,
                $key,
                origin: $origin,
                clientType: $type,
                crossOrigin: $crossOrigin,
            );

            try {
                $this->manager->finishAuthentication(AuthenticationResponse::fromArray($payload));
                self::fail('Invalid client data was accepted.');
            } catch (InvalidClientDataException) {
                self::addToAssertionCount(1);
            }
        }

        $options = $this->manager->beginAuthentication('user-1');
        $payload = $this->authPayload('cred-1', $options->challenge, $key);
        $payload['clientDataJSON'] = Base64Url::encode('{broken-json');

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($payload));
            self::fail('Malformed clientDataJSON was accepted.');
        } catch (InvalidClientDataException) {
            self::addToAssertionCount(1);
        }

        $payload = $this->authPayload('cred-1', $options->challenge, $key);
        $payload['authenticatorData'] = '***';

        $this->expectException(AuthenticationException::class);
        $this->manager->finishAuthentication(AuthenticationResponse::fromArray($payload));
    }

    #[Test]
    public function authenticationRejectsWrongChallengeAndUnknownChallenge(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');
        $options = $this->manager->beginAuthentication('user-1');

        $wrong = $this->authPayload(
            'cred-1',
            $options->challenge,
            $key,
            clientChallenge: Base64Url::encode(random_bytes(32)),
        );

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($wrong));
            self::fail('Wrong challenge was accepted.');
        } catch (ChallengeException) {
            self::addToAssertionCount(1);
        }

        $unknown = $this->authPayload('cred-1', Base64Url::encode(random_bytes(32)), $key);

        $this->expectException(ChallengeException::class);
        $this->manager->finishAuthentication(AuthenticationResponse::fromArray($unknown));
    }

    #[Test]
    public function authenticationRejectsRegistrationChallenge(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');
        $registrationOptions = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $payload = $this->authPayload('cred-1', $registrationOptions->challenge, $key);

        $this->expectException(ChallengeException::class);
        $this->manager->finishAuthentication(AuthenticationResponse::fromArray($payload));
    }

    #[Test]
    public function authenticationRejectsWrongSignatureAndConsumesChallenge(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');
        $options = $this->manager->beginAuthentication('user-1');
        $badPayload = $this->authPayload(
            'cred-1',
            $options->challenge,
            $key,
            rawSignature: Authenticator::sign($key, 'wrong-data'),
        );

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($badPayload));
            self::fail('Wrong signature was accepted.');
        } catch (AuthenticationException) {
            self::addToAssertionCount(1);
        }

        $validPayload = $this->authPayload('cred-1', $options->challenge, $key);

        $this->expectException(ChallengeException::class);
        $this->manager->finishAuthentication(AuthenticationResponse::fromArray($validPayload));
    }

    #[Test]
    public function authenticationRejectsWrongRpIdHashFlagsAndMalformedAuthenticatorData(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');

        $options = $this->manager->beginAuthentication('user-1');
        $wrongRp = $this->authPayload('cred-1', $options->challenge, $key, rpId: 'evil.example.com');

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($wrongRp));
            self::fail('Wrong rpIdHash was accepted.');
        } catch (InvalidAuthenticatorDataException $exception) {
            self::assertStringContainsString('rpIdHash', $exception->getMessage());
        }

        $options = $this->manager->beginAuthentication('user-1');
        $noUp = $this->authPayload('cred-1', $options->challenge, $key, flags: 0x04);

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($noUp));
            self::fail('Missing UP flag was accepted.');
        } catch (InvalidAuthenticatorDataException $exception) {
            self::assertStringContainsString('presence', $exception->getMessage());
        }

        $options = $this->manager->beginAuthentication('user-1');
        $withAt = $this->authPayload(
            'cred-1',
            $options->challenge,
            $key,
            authDataOverride: Authenticator::authDataRegistration($key, 'example.com', 'cred-1'),
        );

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($withAt));
            self::fail('Authentication data with AT flag was accepted.');
        } catch (InvalidAuthenticatorDataException) {
            self::addToAssertionCount(1);
        }

        $requiredOptions = new WebAuthnOptions(
            rpId: 'example.com',
            rpName: 'Example RP',
            allowedOrigins: ['https://example.com'],
            userVerification: 'required',
            clock: static fn (): int => 1700000000,
        );
        $requiredManager = new WebAuthnManager($requiredOptions, $this->credentialStore, $this->challengeStore);
        $options = $requiredManager->beginAuthentication('user-1');
        $noUv = $this->authPayload('cred-1', $options->challenge, $key, flags: 0x01);

        try {
            $requiredManager->finishAuthentication(AuthenticationResponse::fromArray($noUv));
            self::fail('Missing required UV was accepted.');
        } catch (InvalidAuthenticatorDataException $exception) {
            self::assertStringContainsString('verification', $exception->getMessage());
        }

        $options = $this->manager->beginAuthentication('user-1');
        $short = $this->authPayload(
            'cred-1',
            $options->challenge,
            $key,
            authDataOverride: 'short',
        );

        $this->expectException(InvalidAuthenticatorDataException::class);
        $this->manager->finishAuthentication(AuthenticationResponse::fromArray($short));
    }

    #[Test]
    public function authenticationAcceptsExtensionsAndOptionalUv(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');
        $options = $this->manager->beginAuthentication('user-1');
        $clientData = Authenticator::clientData('webauthn.get', $options->challenge);
        $extensions = (new CborEncoder())->encode(['appid' => true]);
        $authData = Authenticator::authDataAuthentication('example.com', 0x01, 2, $extensions);
        $signature = Authenticator::sign($key, $authData . hash('sha256', $clientData, true));
        $payload = [
            'clientDataJSON' => Base64Url::encode($clientData),
            'authenticatorData' => Base64Url::encode($authData),
            'signature' => Base64Url::encode($signature),
            'credentialId' => Base64Url::encode('cred-1'),
        ];

        $result = $this->manager->finishAuthentication(AuthenticationResponse::fromArray($payload));

        self::assertSame(2, $result->newSignCount);
        self::assertFalse($result->userVerified);
    }

    #[Test]
    public function credentialNotFoundAndAllowCredentialsRestrictionsAreEnforced(): void
    {
        $key = Authenticator::key(-7);
        $unknownOptions = $this->manager->beginAuthentication();
        $unknownPayload = $this->authPayload('unknown-cred', $unknownOptions->challenge, $key);

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($unknownPayload));
            self::fail('Unknown credential was accepted.');
        } catch (CredentialNotFoundException) {
            self::addToAssertionCount(1);
        }

        $this->registerCredential('user-1', $key, 'cred-1');
        $this->registerCredential('user-2', $key, 'cred-2');
        $cred1 = Base64Url::encode('cred-1');
        $cred2 = Base64Url::encode('cred-2');

        $discoverable = $this->manager->beginAuthentication();
        $notAllowedPayload = $this->authPayload('cred-2', $discoverable->challenge, $key);
        $this->manager->finishAuthentication(AuthenticationResponse::fromArray($notAllowedPayload));

        $restricted = $this->manager->beginAuthentication(null, [$cred1]);
        $restrictedPayload = $this->authPayload('cred-2', $restricted->challenge, $key);

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($restrictedPayload));
            self::fail('Credential outside allowCredentials was accepted.');
        } catch (CredentialNotFoundException $exception) {
            self::assertStringContainsString('not allowed', $exception->getMessage());
        }

        $emptyIntersection = $this->manager->beginAuthentication('user-1', [$cred2]);
        self::assertSame([], $emptyIntersection->publicKey['allowCredentials']);
        $emptyPayload = $this->authPayload('cred-1', $emptyIntersection->challenge, $key);

        $this->expectException(CredentialNotFoundException::class);
        $this->manager->finishAuthentication(AuthenticationResponse::fromArray($emptyPayload));
    }

    #[Test]
    public function discoverableLoginValidatesUserHandle(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');

        $options = $this->manager->beginAuthentication();
        $payload = $this->authPayload('cred-1', $options->challenge, $key, userHandle: 'user-1');
        $result = $this->manager->finishAuthentication(AuthenticationResponse::fromArray($payload));
        self::assertSame('user-1', $result->userId);

        $options = $this->manager->beginAuthentication();
        $payload = $this->authPayload('cred-1', $options->challenge, $key, userHandle: null, signCount: 2);
        $result = $this->manager->finishAuthentication(AuthenticationResponse::fromArray($payload));
        self::assertSame('user-1', $result->userId);
        self::assertSame(2, $result->newSignCount);

        $options = $this->manager->beginAuthentication();
        $mismatch = $this->authPayload('cred-1', $options->challenge, $key, userHandle: 'user-2');

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($mismatch));
            self::fail('Mismatched userHandle was accepted.');
        } catch (AuthenticationException $exception) {
            self::assertStringContainsString('userHandle', $exception->getMessage());
        }

        $options = $this->manager->beginAuthentication('user-1');
        $knownUserMismatch = $this->authPayload('cred-1', $options->challenge, $key, userHandle: 'user-2');

        $this->expectException(AuthenticationException::class);
        $this->manager->finishAuthentication(AuthenticationResponse::fromArray($knownUserMismatch));
    }

    #[Test]
    public function signCountRulesDetectClonesAndAllowZeroCountPasskeys(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1', 5);

        $options = $this->manager->beginAuthentication('user-1');
        $equal = $this->authPayload('cred-1', $options->challenge, $key, signCount: 5);

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($equal));
            self::fail('Non-increasing signCount was accepted.');
        } catch (CredentialCloneDetectedException $exception) {
            self::assertStringContainsString('signCount', $exception->getMessage());
        }

        self::assertSame(5, $this->credentialStore->findByCredentialId(Base64Url::encode('cred-1'))?->signCount);
        $options = $this->manager->beginAuthentication('user-1');
        $lower = $this->authPayload('cred-1', $options->challenge, $key, signCount: 4);

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($lower));
            self::fail('Lower signCount was accepted.');
        } catch (CredentialCloneDetectedException) {
            self::addToAssertionCount(1);
        }

        $this->registerCredential('passkey-user', $key, 'passkey-cred', 0);
        $options = $this->manager->beginAuthentication('passkey-user');
        $zero = $this->authPayload('passkey-cred', $options->challenge, $key, signCount: 0);
        $zeroResult = $this->manager->finishAuthentication(AuthenticationResponse::fromArray($zero));
        self::assertSame(0, $zeroResult->newSignCount);

        $options = $this->manager->beginAuthentication('passkey-user');
        $one = $this->authPayload('passkey-cred', $options->challenge, $key, signCount: 1);
        $oneResult = $this->manager->finishAuthentication(AuthenticationResponse::fromArray($one));
        self::assertSame(1, $oneResult->newSignCount);
        self::assertSame(1, $this->credentialStore->findByCredentialId(Base64Url::encode('passkey-cred'))?->signCount);
    }

    #[Test]
    public function finishAuthenticationFromJsonAndResponseFactoriesWork(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-json');
        $options = $this->manager->beginAuthentication('user-1');
        $payload = $this->authPayload('cred-json', $options->challenge, $key, signCount: 2);
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        $result = $this->manager->finishAuthenticationFromJson($json);

        self::assertSame('user-1', $result->userId);
        self::assertSame(2, $result->newSignCount);

        $options = $this->manager->beginAuthentication('user-1');
        $payload = $this->authPayload('cred-json', $options->challenge, $key, signCount: 3);
        $payload['rawId'] = $payload['credentialId'];
        unset($payload['credentialId']);
        $result = $this->manager->finishAuthenticationFromJson($payload);
        self::assertSame(3, $result->newSignCount);

        foreach (['{bad-json', '[]', '{"clientDataJSON":"x"}'] as $badJson) {
            try {
                AuthenticationResponse::fromJson($badJson);
                self::fail('Malformed authentication JSON was accepted.');
            } catch (AuthenticationException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            new AuthenticationResponse('x', 'y', 'z', '');
            self::fail('Empty credentialId was accepted.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(AuthenticationException::class);
        AuthenticationResponse::fromArray([
            'clientDataJSON' => 'x',
            'authenticatorData' => 'y',
            'signature' => 'z',
            'credentialId' => 'c',
            'userHandle' => 123,
        ]);
    }

    #[Test]
    public function authenticationAcceptsNormalizedAllowedOriginAndRejectsWhitespaceOrigin(): void
    {
        $key = Authenticator::key(-7);
        $this->registerCredential('user-1', $key, 'cred-1');
        $options = $this->manager->beginAuthentication('user-1');
        $payload = $this->authPayload(
            'cred-1',
            $options->challenge,
            $key,
            origin: 'HTTPS://Example.COM:443',
        );
        $result = $this->manager->finishAuthentication(AuthenticationResponse::fromArray($payload));
        self::assertSame('user-1', $result->userId);

        $options = $this->manager->beginAuthentication('user-1');
        $invalid = $this->authPayload(
            'cred-1',
            $options->challenge,
            $key,
            origin: "https://example.com\t",
        );

        try {
            $this->manager->finishAuthentication(AuthenticationResponse::fromArray($invalid));
            self::fail('Origin with whitespace was accepted.');
        } catch (InvalidClientDataException) {
            self::addToAssertionCount(1);
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function authPayload(
        string $credentialId,
        string $challenge,
        TestKey $key,
        ?string $userHandle = null,
        int $signCount = 1,
        int $flags = 0x05,
        string $origin = 'https://example.com',
        string $clientType = 'webauthn.get',
        bool $crossOrigin = false,
        string $rpId = 'example.com',
        ?string $clientChallenge = null,
        ?string $rawSignature = null,
        ?string $authDataOverride = null,
    ): array {
        $clientData = Authenticator::clientData($clientType, $clientChallenge ?? $challenge, $origin, $crossOrigin);
        $authData = $authDataOverride ?? Authenticator::authDataAuthentication($rpId, $flags, $signCount);
        $signature = $rawSignature ?? Authenticator::sign($key, $authData . hash('sha256', $clientData, true));

        return [
            'clientDataJSON' => Base64Url::encode($clientData),
            'authenticatorData' => Base64Url::encode($authData),
            'signature' => Base64Url::encode($signature),
            'credentialId' => Base64Url::encode($credentialId),
            'userHandle' => $userHandle === null ? null : Base64Url::encode($userHandle),
        ];
    }

    private function registerCredential(
        string $userId,
        TestKey $key,
        string $credentialId,
        int $signCount = 0,
    ): Credential {
        $options = $this->manager->beginRegistration($userId, 'user-' . $userId, 'User ' . $userId);
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', $credentialId, 0x45, $signCount);
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            $credentialId,
            $clientData,
            Authenticator::noneAttestation($authData),
        ));

        return $this->manager->finishRegistration($response);
    }
}
