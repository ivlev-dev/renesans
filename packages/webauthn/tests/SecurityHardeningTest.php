<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebAuthn\AtomicCredentialStoreInterface;
use Renesans\WebAuthn\Credential;
use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\RegistrationException;
use Renesans\WebAuthn\RegistrationResponse;
use Renesans\WebAuthn\Tests\Support\Authenticator;
use Renesans\WebAuthn\UnsupportedAttestationException;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;

final class SecurityHardeningTest extends TestCase
{
    private function options(): WebAuthnOptions
    {
        return new WebAuthnOptions(
            rpId: 'example.com',
            rpName: 'Example RP',
            allowedOrigins: ['https://example.com'],
            timeout: 60000,
            clock: static fn (): int => 1700000000,
        );
    }

    private function clock(): \Closure
    {
        return static fn (): int => 1700000000;
    }

    private function x5cResponse(WebAuthnManager $manager, string $credentialId): RegistrationResponse
    {
        $key = Authenticator::key(-7);
        $options = $manager->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $options->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', $credentialId);
        $x5c = Authenticator::packedX5cAttestation($key, $authData, $clientData);

        return RegistrationResponse::fromArray(
            Authenticator::registrationResponse($credentialId, $clientData, $x5c['attestationObject']),
        );
    }

    #[Test]
    public function packedX5cAttestationFailsClosedWithoutValidator(): void
    {
        $clock = $this->clock();
        $manager = new WebAuthnManager(
            $this->options(),
            new InMemoryCredentialStore($clock),
            new InMemoryChallengeStore($clock),
        );
        $response = $this->x5cResponse($manager, 'cred-x5c');

        try {
            $manager->finishRegistration($response);
            self::fail('Expected x5c attestation without validator to be rejected');
        } catch (UnsupportedAttestationException $exception) {
            self::assertStringContainsString('x5cValidator', $exception->getMessage());
        }
    }

    #[Test]
    public function packedX5cAttestationRequiresExplicitOptInToSkipValidator(): void
    {
        $options = new WebAuthnOptions(
            rpId: 'example.com',
            rpName: 'Example RP',
            allowedOrigins: ['https://example.com'],
            timeout: 60000,
            clock: $this->clock(),
            allowUnverifiedX5c: true,
        );
        $credentialStore = new InMemoryCredentialStore($options->clock);
        $challengeStore = new InMemoryChallengeStore($options->clock);
        $manager = new WebAuthnManager($options, $credentialStore, $challengeStore);
        $response = $this->x5cResponse($manager, 'cred-x5c-optin');

        $credential = $manager->finishRegistration($response);
        self::assertSame('cred-x5c-optin', Base64Url::decode($credential->credentialId));
    }

    #[Test]
    public function atomicCredentialStorePreventsOverwritingRegisteredCredential(): void
    {
        $store = new InMemoryCredentialStore();
        $racing = new class ($store) implements AtomicCredentialStoreInterface {
            public function __construct(private readonly InMemoryCredentialStore $inner)
            {
            }

            public function save(Credential $credential): void
            {
                $this->inner->save($credential);
            }

            public function saveIfAbsent(Credential $credential): bool
            {
                return $this->inner->saveIfAbsent($credential);
            }

            public function findByCredentialId(string $credentialId): ?Credential
            {
                return null;
            }

            public function findByUserId(string $userId): array
            {
                return $this->inner->findByUserId($userId);
            }

            public function updateSignCount(string $credentialId, int $signCount): void
            {
                $this->inner->updateSignCount($credentialId, $signCount);
            }

            public function delete(string $credentialId): void
            {
                $this->inner->delete($credentialId);
            }
        };
        $store->save(new Credential(
            credentialId: Base64Url::encode('cred-race'),
            userId: 'user-original',
            publicKeyCose: 'AQID',
        ));
        $key = Authenticator::key(-7);
        $x5cOptions = $this->options();
        $challengeStore = new InMemoryChallengeStore($this->clock());
        $manager = new WebAuthnManager($x5cOptions, $racing, $challengeStore);
        $registration = $manager->beginRegistration('user-1', 'alice', 'Alice');
        $clientData = Authenticator::clientData('webauthn.create', $registration->challenge);
        $authData = Authenticator::authDataRegistration($key, 'example.com', 'cred-race');
        $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
            'cred-race',
            $clientData,
            Authenticator::noneAttestation($authData),
        ));

        try {
            $manager->finishRegistration($response);
            self::fail('Expected duplicate credential race rejection');
        } catch (RegistrationException $exception) {
            self::assertStringContainsString('already registered', $exception->getMessage());
        }

        self::assertSame('user-original', $store->findByCredentialId(Base64Url::encode('cred-race'))?->userId);
    }
}
