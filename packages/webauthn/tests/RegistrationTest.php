<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebAuthn\CborByteString;
use Renesans\WebAuthn\ChallengeException;
use Renesans\WebAuthn\CoseKey;
use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\InvalidAuthenticatorDataException;
use Renesans\WebAuthn\InvalidClientDataException;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\RegistrationException;
use Renesans\WebAuthn\RegistrationOptions;
use Renesans\WebAuthn\RegistrationResponse;
use Renesans\WebAuthn\RegisteredCredential;
use Renesans\WebAuthn\Tests\Support\Authenticator;
use Renesans\WebAuthn\Tests\Support\TestKey;
use Renesans\WebAuthn\UnsupportedAttestationException;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;
use Renesans\WebAuthn\WebAuthnUser;

final class RegistrationTest extends TestCase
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
    public function beginRegistrationBuildsJsonReadyOptionsAndStoresChallenge(): void
    {
        $exclude = [Base64Url::encode('cred-a'), Base64Url::encode('cred-b')];
        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice', $exclude);
        $array = $options->toArray();

        self::assertSame($options->challenge, $array['challenge']);
        self::assertSame($options->publicKey, $array['publicKey']);
        self::assertSame($array, json_decode($options->toJson(), true, 32, JSON_THROW_ON_ERROR));

        $publicKey = $options->publicKey;
        self::assertSame(['id' => 'example.com', 'name' => 'Example RP'], $publicKey['rp']);
        self::assertSame([
            'id' => Base64Url::encode('user-1'),
            'name' => 'alice',
            'displayName' => 'Alice',
        ], $publicKey['user']);
        self::assertSame($options->challenge, $publicKey['challenge']);
        self::assertSame([
            ['type' => 'public-key', 'alg' => -7],
            ['type' => 'public-key', 'alg' => -35],
            ['type' => 'public-key', 'alg' => -36],
            ['type' => 'public-key', 'alg' => -8],
            ['type' => 'public-key', 'alg' => -257],
        ], $publicKey['pubKeyCredParams']);
        self::assertSame(60000, $publicKey['timeout']);
        self::assertSame('none', $publicKey['attestation']);
        self::assertSame([
            'residentKey' => 'preferred',
            'requireResidentKey' => false,
            'userVerification' => 'preferred',
        ], $publicKey['authenticatorSelection']);
        self::assertSame([
            ['type' => 'public-key', 'id' => $exclude[0]],
            ['type' => 'public-key', 'id' => $exclude[1]],
        ], $publicKey['excludeCredentials']);
        self::assertSame(32, strlen(Base64Url::decode($options->challenge)));
        self::assertSame(1, $this->challengeStore->count());
    }

    #[Test]
    public function beginRegistrationAcceptsWebAuthnUser(): void
    {
        $user = new WebAuthnUser('user-2', 'bob', 'Bob Builder');
        $options = $this->manager->beginRegistration($user);

        self::assertSame(Base64Url::encode('user-2'), $options->publicKey['user']['id']);
        self::assertSame('bob', $options->publicKey['user']['name']);
        self::assertSame('Bob Builder', $options->publicKey['user']['displayName']);
    }

    #[Test]
    public function beginRegistrationValidatesUserFieldsAndExcludedIds(): void
    {
        foreach ([
            fn () => $this->manager->beginRegistration('', 'alice', 'Alice'),
            fn () => $this->manager->beginRegistration('user-1', '', 'Alice'),
            fn () => $this->manager->beginRegistration('user-1', 'alice', ''),
            fn () => $this->manager->beginRegistration('user-1', 'alice', 'Alice', ['not valid!']),
            fn () => $this->manager->beginRegistration('user-1', 'alice', 'Alice', ['AB']),
        ] as $call) {
            try {
                $call();
                self::fail('Invalid registration input was accepted.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function registrationWithNoneAttestationHappyPath(): void
    {
        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $key = Authenticator::key(-7);
        $credentialId = 'credential-raw-id-1';
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', $credentialId, 0x5d, 5);
        $attestationObject = Authenticator::noneAttestation($authData);
        $response = RegistrationResponse::fromArray(
            Authenticator::registrationResponse($credentialId, $clientData, $attestationObject, ['internal', 'hybrid']),
        );

        $credential = $this->manager->finishRegistration($response);

        self::assertInstanceOf(RegisteredCredential::class, $credential);
        self::assertSame(Base64Url::encode($credentialId), $credential->credentialId);
        self::assertSame('user-1', $credential->userId);
        self::assertSame('alice', $credential->userName);
        self::assertSame('Alice', $credential->displayName);
        self::assertSame(5, $credential->signCount);
        self::assertSame(CoseKey::fromArray($key->coseKey)->toBase64Url(), $credential->publicKeyCose);
        self::assertSame('00112233445566778899aabbccddeeff', $credential->aaguid);
        self::assertSame(['internal', 'hybrid'], $credential->transports);
        self::assertSame(1700000000, $credential->createdAt);
        self::assertSame(1700000000, $credential->updatedAt);
        self::assertTrue($credential->backupEligible);
        self::assertTrue($credential->backupState);
        self::assertSame($credential, $this->credentialStore->findByCredentialId($credential->credentialId));
        self::assertSame([$credential], $this->credentialStore->findByUserId('user-1'));

        $this->expectException(ChallengeException::class);
        $this->manager->finishRegistration($response);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function packedAlgorithmProvider(): array
    {
        return [
            'ES256' => [-7],
            'ES384' => [-35],
            'ES512' => [-36],
            'EdDSA' => [-8],
            'RS256' => [-257],
            'RS384' => [-258],
            'RS512' => [-259],
        ];
    }

    #[Test]
    #[DataProvider('packedAlgorithmProvider')]
    public function registrationWithPackedSelfAttestationSupportsAlgorithm(int $alg): void
    {
        $key = Authenticator::key($alg);
        $userId = 'user-' . $alg;
        $credentialId = 'credential-' . $alg;
        $options = $this->manager->beginRegistration($userId, 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', $credentialId);
        $attestationObject = Authenticator::packedSelfAttestation($key, $authData, $clientData);
        $response = RegistrationResponse::fromArray(
            Authenticator::registrationResponse($credentialId, $clientData, $attestationObject),
        );

        $credential = $this->manager->finishRegistration($response);

        self::assertSame($userId, $credential->userId);
        self::assertSame($credentialId, Base64Url::decode($credential->credentialId));
        self::assertSame($key->coseKey, CoseKey::fromBase64Url($credential->publicKeyCose)->toArray());
    }

    #[Test]
    public function registrationWithPackedBasicX5cAttestationInvokesChainValidator(): void
    {
        $called = false;
        $receivedCertificates = [];
        $manager = new WebAuthnManager(
            $this->options,
            $this->credentialStore,
            $this->challengeStore,
            static function (array $certificates, array $attStmt) use (&$called, &$receivedCertificates): bool {
                $called = true;
                $receivedCertificates = $certificates;

                return is_int($attStmt['alg'] ?? null);
            },
        );
        $key = Authenticator::key(-7);
        $options = $manager->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-x5c');
        $x5c = Authenticator::packedX5cAttestation($key, $authData, $clientData);
        $response = RegistrationResponse::fromArray(
            Authenticator::registrationResponse('cred-x5c', $clientData, $x5c['attestationObject']),
        );

        $credential = $manager->finishRegistration($response);

        self::assertTrue($called);
        self::assertCount(1, $receivedCertificates);
        self::assertStringContainsString('BEGIN CERTIFICATE', $receivedCertificates[0]);
        self::assertSame('user-1', $credential->userId);
    }

    #[Test]
    public function packedX5cAttestationRejectsRejectedChainAndWrongSignature(): void
    {
        $key = Authenticator::key(-7);
        $rejecting = new WebAuthnManager(
            $this->options,
            $this->credentialStore,
            $this->challengeStore,
            static fn (array $certificates, array $attStmt): bool => false,
        );
        $options = $rejecting->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-x5c');
        $x5c = Authenticator::packedX5cAttestation($key, $authData, $clientData);
        $response = RegistrationResponse::fromArray(
            Authenticator::registrationResponse('cred-x5c', $clientData, $x5c['attestationObject']),
        );

        try {
            $rejecting->finishRegistration($response);
            self::fail('Rejected certificate chain was accepted.');
        } catch (UnsupportedAttestationException $exception) {
            self::assertStringContainsString('chain', $exception->getMessage());
        }

        $options = $this->manager->beginRegistration('user-2', 'bob', 'Bob');
        $firstClientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-x5c-2');
        $x5c = Authenticator::packedX5cAttestation($key, $authData, $firstClientData);
        $secondOptions = $this->manager->beginRegistration('user-2', 'bob', 'Bob');
        $secondClientData = Authenticator::clientData('webauthn.create', $secondOptions->challenge);
        $response = RegistrationResponse::fromArray(
            Authenticator::registrationResponse('cred-x5c-2', $secondClientData, $x5c['attestationObject']),
        );

        $this->expectException(UnsupportedAttestationException::class);
        $this->manager->finishRegistration($response);
    }

    #[Test]
    public function registrationRejectsWrongChallengeAndWrongType(): void
    {
        $key = Authenticator::key(-7);

        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $wrongClientData = Authenticator::clientData('webauthn.create', Base64Url::encode(random_bytes(32)));
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-1');
        $wrongResponse = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $wrongClientData,
            Authenticator::noneAttestation($authData),
        ));

        try {
            $this->manager->finishRegistration($wrongResponse);
            self::fail('Wrong challenge was accepted.');
        } catch (ChallengeException $exception) {
            self::assertStringContainsString('Challenge', $exception->getMessage());
        }

        $authOptions = $this->manager->beginAuthentication('user-1');
        $wrongTypeClientData = Authenticator::clientData('webauthn.create', $authOptions->challenge);
        $wrongTypeResponse = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $wrongTypeClientData,
            Authenticator::noneAttestation($authData),
        ));

        $this->expectException(ChallengeException::class);
        $this->manager->finishRegistration($wrongTypeResponse);
    }

    #[Test]
    public function registrationRejectsOriginCrossOriginTypeAndClientDataErrors(): void
    {
        $key = Authenticator::key(-7);
        $validAuthData = static fn (): string => Authenticator::authDataRegistration($key, 'example.com', 'cred-1');

        $cases = [
            ['https://evil.com', false, 'webauthn.create', InvalidClientDataException::class],
            ['http://example.com', false, 'webauthn.create', InvalidClientDataException::class],
            ['https://example.com', true, 'webauthn.create', InvalidClientDataException::class],
            ['https://example.com', false, 'webauthn.get', InvalidClientDataException::class],
        ];

        foreach ($cases as [$origin, $crossOrigin, $type, $exceptionClass]) {
            $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
            $clientData = Authenticator::clientData($type, $options->challenge, $origin, $crossOrigin);
            $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
                'cred-1',
                $clientData,
                Authenticator::noneAttestation($validAuthData()),
            ));

            try {
                $this->manager->finishRegistration($response);
                self::fail('Invalid client data was accepted.');
            } catch (\Throwable $exception) {
                self::assertInstanceOf($exceptionClass, $exception);
            }
        }

        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $malformed = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            '{not-json',
            Authenticator::noneAttestation($validAuthData()),
        ));

        try {
            $this->manager->finishRegistration($malformed);
            self::fail('Malformed clientDataJSON was accepted.');
        } catch (InvalidClientDataException) {
            self::addToAssertionCount(1);
        }

        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $arrayClientData = json_encode(['type' => 'webauthn.create', 'challenge' => $options->challenge], JSON_THROW_ON_ERROR);
        $missingOrigin = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $arrayClientData,
            Authenticator::noneAttestation($validAuthData()),
        ));

        $this->expectException(InvalidClientDataException::class);
        $this->manager->finishRegistration($missingOrigin);
    }

    #[Test]
    public function registrationRejectsBadRpIdHashMissingUpAndMissingRequiredUv(): void
    {
        $key = Authenticator::key(-7);

        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $wrongRp = Authenticator::authDataRegistration($key, 'evil.example.com', 'cred-1');
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $clientData,
            Authenticator::noneAttestation($wrongRp),
        ));

        try {
            $this->manager->finishRegistration($response);
            self::fail('Wrong rpIdHash was accepted.');
        } catch (InvalidAuthenticatorDataException $exception) {
            self::assertStringContainsString('rpIdHash', $exception->getMessage());
        }

        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $noUp = Authenticator::authDataRegistration($key, 'example.com', 'cred-1', 0x44);
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $clientData,
            Authenticator::noneAttestation($noUp),
        ));

        try {
            $this->manager->finishRegistration($response);
            self::fail('Missing UP flag was accepted.');
        } catch (InvalidAuthenticatorDataException $exception) {
            self::assertStringContainsString('presence', $exception->getMessage());
        }

        $requiredOptions = new WebAuthnOptions(
            rpId: 'example.com',
            rpName: 'Example RP',
            allowedOrigins: ['https://example.com'],
            userVerification: 'required',
            clock: static fn (): int => 1700000000,
        );
        $requiredManager = new WebAuthnManager($requiredOptions, $this->credentialStore, $this->challengeStore);
        $options = $requiredManager->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $noUv = Authenticator::authDataRegistration($key, 'example.com', 'cred-1', 0x41);
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $clientData,
            Authenticator::noneAttestation($noUv),
        ));

        $this->expectException(InvalidAuthenticatorDataException::class);
        $requiredManager->finishRegistration($response);
    }

    #[Test]
    public function excludedCredentialAndDuplicateCredentialAreRejected(): void
    {
        $key = Authenticator::key(-7);
        $credentialId = 'excluded-credential';
        $excludedId = Base64Url::encode($credentialId);
        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice', [$excludedId]);
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', $credentialId);
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            $credentialId,
            $clientData,
            Authenticator::noneAttestation($authData),
        ));

        try {
            $this->manager->finishRegistration($response);
            self::fail('Excluded credential was registered.');
        } catch (RegistrationException $exception) {
            self::assertStringContainsString('excluded', $exception->getMessage());
        }

        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            $credentialId,
            $clientData,
            Authenticator::noneAttestation($authData),
        ));
        $this->manager->finishRegistration($response);

        $options = $this->manager->beginRegistration('user-2', 'bob', 'Bob');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $duplicateResponse = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            $credentialId,
            $clientData,
            Authenticator::noneAttestation($authData),
        ));

        $this->expectException(RegistrationException::class);
        $this->manager->finishRegistration($duplicateResponse);
    }

    #[Test]
    public function unsupportedFormatsAlgorithmsAndMalformedAttestationsAreRejected(): void
    {
        $key = Authenticator::key(-7);
        $build = function (string $challenge, string $authData, string $attestationObject): RegistrationResponse {
            $clientData = Authenticator::clientData('webauthn.create', $challenge);

            return RegistrationResponse::fromArray(
                Authenticator::registrationResponse('cred-bad', $clientData, $attestationObject),
            );
        };

        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-bad');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $cases = [
            'unsupported fmt' => Authenticator::attestationObject('fido-u2f', [], $authData),
            'none with non-empty attStmt' => Authenticator::attestationObject('none', ['x' => 1], $authData),
            'packed missing sig' => Authenticator::attestationObject('packed', ['alg' => -7], $authData),
            'packed unsupported alg' => Authenticator::attestationObject('packed', [
                'alg' => -65535,
                'sig' => new CborByteString('sig'),
            ], $authData),
            'packed self alg mismatch' => Authenticator::attestationObject('packed', [
                'alg' => -35,
                'sig' => new CborByteString(Authenticator::sign($key, $authData . hash('sha256', $clientData, true))),
            ], $authData),
            'packed ecdaa' => Authenticator::attestationObject('packed', [
                'alg' => -7,
                'sig' => new CborByteString('sig'),
                'ecdaaKeyId' => new CborByteString('id'),
            ], $authData),
            'packed malformed x5c' => Authenticator::attestationObject('packed', [
                'alg' => -7,
                'sig' => new CborByteString('sig'),
                'x5c' => [new CborByteString('not-a-cert')],
            ], $authData),
            'packed empty x5c' => Authenticator::attestationObject('packed', [
                'alg' => -7,
                'sig' => new CborByteString('sig'),
                'x5c' => [],
            ], $authData),
            'packed bad self signature' => Authenticator::attestationObject('packed', [
                'alg' => -7,
                'sig' => new CborByteString('not-a-signature'),
            ], $authData),
        ];

        foreach ($cases as $label => $attestationObject) {
            $freshOptions = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
            $freshClientData = Authenticator::clientData('webauthn.create', $freshOptions->challenge);
            $freshResponse = $build($freshOptions->challenge, $authData, $attestationObject);

            try {
                $this->manager->finishRegistration($freshResponse);
                self::fail('Unsupported attestation was accepted: ' . $label);
            } catch (UnsupportedAttestationException) {
                self::addToAssertionCount(1);
            }
        }

        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $malformedClientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $malformedCbor = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-bad',
            $malformedClientData,
            "\xa1\x01",
        ));

        try {
            $this->manager->finishRegistration($malformedCbor);
            self::fail('Malformed attestation CBOR was accepted.');
        } catch (RegistrationException $exception) {
            self::assertNotInstanceOf(UnsupportedAttestationException::class, $exception);
        }

        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $truncatedAttestation = Authenticator::attestationObject('none', [], 'short');
        $truncatedResponse = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-bad',
            Authenticator::clientData('webauthn.create', $options->challenge),
            $truncatedAttestation,
        ));

        $this->expectException(InvalidAuthenticatorDataException::class);
        $this->manager->finishRegistration($truncatedResponse);
    }

    #[Test]
    public function failedCeremonyConsumesChallenge(): void
    {
        $key = Authenticator::key(-7);
        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $wrongAuthData = Authenticator::authDataRegistration($key, 'wrong.example.com', 'cred-1');
        $badResponse = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $clientData,
            Authenticator::noneAttestation($wrongAuthData),
        ));

        try {
            $this->manager->finishRegistration($badResponse);
            self::fail('Wrong rpIdHash was accepted.');
        } catch (InvalidAuthenticatorDataException) {
            self::addToAssertionCount(1);
        }

        $validAuthData = Authenticator::authDataRegistration($key, 'example.com', 'cred-1');
        $replay = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $clientData,
            Authenticator::noneAttestation($validAuthData),
        ));

        $this->expectException(ChallengeException::class);
        $this->manager->finishRegistration($replay);
    }

    #[Test]
    public function wrongOriginConsumesChallenge(): void
    {
        $key = Authenticator::key(-7);
        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-1');
        $badClientData = Authenticator::clientData('webauthn.create', $options->challenge, 'https://evil.com');
        $badResponse = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $badClientData,
            Authenticator::noneAttestation($authData),
        ));

        try {
            $this->manager->finishRegistration($badResponse);
            self::fail('Wrong origin was accepted.');
        } catch (InvalidClientDataException) {
            self::addToAssertionCount(1);
        }

        $goodClientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $retry = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-1',
            $goodClientData,
            Authenticator::noneAttestation($authData),
        ));

        $this->expectException(ChallengeException::class);
        $this->manager->finishRegistration($retry);
    }

    #[Test]
    public function finishRegistrationFromJsonAndResponseFactoriesWork(): void
    {
        $key = Authenticator::key(-7);
        $options = $this->manager->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-json');
        $payload = Authenticator::registrationResponse('cred-json', $clientData, Authenticator::noneAttestation($authData));
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        $credential = $this->manager->finishRegistrationFromJson($json);

        self::assertSame('cred-json', Base64Url::decode($credential->credentialId));
        $parsed = RegistrationResponse::fromJson($json);
        self::assertSame($payload['clientDataJSON'], $parsed->clientDataJSON);
        self::assertSame($payload['attestationObject'], $parsed->attestationObject);
        self::assertSame($credential->credentialId, $this->credentialStore->findByCredentialId($credential->credentialId)?->credentialId);

        foreach (['{bad-json', '[]', '{"clientDataJSON":""}'] as $badJson) {
            try {
                RegistrationResponse::fromJson($badJson);
                self::fail('Malformed registration JSON was accepted.');
            } catch (RegistrationException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            new RegistrationResponse('x', 'y', ['']);
            self::fail('Empty transport was accepted.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(RegistrationException::class);
        RegistrationResponse::fromArray(['clientDataJSON' => 'x', 'attestationObject' => 'y', 'transports' => 'internal']);
    }
}
