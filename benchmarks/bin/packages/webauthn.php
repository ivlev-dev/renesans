<?php

declare(strict_types=1);

use Renesans\WebAuthn\AuthenticationResponse;
use Renesans\WebAuthn\CborDecoder;
use Renesans\WebAuthn\CborEncoder;
use Renesans\WebAuthn\ChallengeData;
use Renesans\WebAuthn\CoseKey;
use Renesans\WebAuthn\Credential;
use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\Internal\AuthenticatorData;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\Internal\ClientData;
use Renesans\WebAuthn\Internal\Origin;
use Renesans\WebAuthn\RegistrationResponse;
use Renesans\WebAuthn\Tests\Support\Authenticator;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$clock = static fn (): int => 1700000000;
$options = new WebAuthnOptions(
    rpId: 'example.com',
    rpName: 'Example RP',
    allowedOrigins: ['https://example.com', 'http://localhost:5173'],
    timeout: 60000,
    clock: $clock,
);

$ecKey = Authenticator::key(-7);
$edKey = Authenticator::key(-8);
$rsaKey = Authenticator::key(-257);
$ecCose = CoseKey::fromArray($ecKey->coseKey);
$edCose = CoseKey::fromArray($edKey->coseKey);
$rsaCose = CoseKey::fromArray($rsaKey->coseKey);
$ecCoseCbor = $ecCose->toCbor();
$ecCoseB64 = $ecCose->toBase64Url();
$encodedCoseCbor = Authenticator::coseKeyBytes($ecKey);

$encoder = new CborEncoder();
$decoder = new CborDecoder(maxDepth: 32, maxBytes: 1048576);
$coseDecoder = new CborDecoder(maxDepth: 16, maxBytes: 65536);

$credentialIdRaw = 'credential-raw-id-1';
$fixedChallenge = Base64Url::encode(str_repeat("\x01", 32));
$clientDataCreate = Authenticator::clientData('webauthn.create', $fixedChallenge);
$clientDataGet = Authenticator::clientData('webauthn.get', $fixedChallenge);
$authDataRegistration = Authenticator::authDataRegistration($ecKey, 'example.com', $credentialIdRaw, 0x45, 0);
$authDataAuthentication = Authenticator::authDataAuthentication('example.com', 0x05, 0);
$attestationNone = Authenticator::noneAttestation($authDataRegistration);
$attestationPacked = Authenticator::packedSelfAttestation($ecKey, $authDataRegistration, $clientDataCreate);

$typicalMap = [
    'fmt' => 'packed',
    'attStmt' => [
        'alg' => -7,
        'sig' => new Renesans\WebAuthn\CborByteString(str_repeat("\xaa", 64)),
    ],
    'authData' => new Renesans\WebAuthn\CborByteString($authDataRegistration),
];
$typicalCbor = $encoder->encode($typicalMap);

$coseSpecBytes = new Renesans\WebAuthn\CborByteString(str_repeat("\x11", 32));
$coseCborInput = $encoder->encode([
    1 => 2,
    3 => -7,
    -1 => 1,
    -2 => $coseSpecBytes,
    -3 => new Renesans\WebAuthn\CborByteString(str_repeat("\x22", 32)),
]);

$signedData = $authDataAuthentication . hash('sha256', $clientDataGet, true);
$ecSignature = Authenticator::sign($ecKey, $signedData);
$edSignature = Authenticator::sign($edKey, $signedData);
$rsaSignature = Authenticator::sign($rsaKey, $signedData);

$runBench('webauthn_cbor_encode_typical', 'webauthn', 'CborEncoder on typical attestation map with byte strings', static function () use ($encoder, $typicalMap): void {
    $encoder->encode($typicalMap);
});

$runBench('webauthn_cbor_decode_typical', 'webauthn', 'CborDecoder on typical attestationObject/authData/COSE-sized payload', static function () use ($decoder, $typicalCbor): void {
    $decoder->decode($typicalCbor);
});

$runBench('webauthn_cbor_decode_cose_key', 'webauthn', 'CborDecoder on ES256 COSE key map (16 depth / 64 KiB decoder)', static function () use ($coseDecoder, $encodedCoseCbor): void {
    $coseDecoder->decode($encodedCoseCbor);
});

$runBench('webauthn_cose_from_cbor', 'webauthn', 'CoseKey::fromCbor parse + EC public key validation', static function () use ($ecCoseCbor): void {
    CoseKey::fromCbor($ecCoseCbor);
});

$runBench('webauthn_cose_from_array', 'webauthn', 'CoseKey::fromArray ES256 map parse + EC validation', static function () use ($ecKey): void {
    CoseKey::fromArray($ecKey->coseKey);
});

$runBench('webauthn_cose_verify_es256', 'webauthn', 'CoseKey::verify ES256 with precomputed key/signature', static function () use ($ecCose, $ecSignature, $signedData): void {
    $ecCose->verify($ecSignature, $signedData);
});

$runBench('webauthn_cose_verify_eddsa', 'webauthn', 'CoseKey::verify EdDSA with precomputed key/signature', static function () use ($edCose, $edSignature, $signedData): void {
    $edCose->verify($edSignature, $signedData);
});

$runBench('webauthn_cose_verify_rs256', 'webauthn', 'CoseKey::verify RS256 with precomputed key/signature', static function () use ($rsaCose, $rsaSignature, $signedData): void {
    $rsaCose->verify($rsaSignature, $signedData);
});

$authDataEncoded = Base64Url::encode($signedData);
$runBench('webauthn_base64url_roundtrip', 'webauthn', 'Base64Url::encode + decode of authData-sized payload', static function () use ($authDataEncoded): void {
    Base64Url::decode($authDataEncoded);
    Base64Url::encode(Base64Url::decode($authDataEncoded));
});

$clientDataJson = $clientDataGet;
$runBench('webauthn_clientdata_parse_origin_validate', 'webauthn', 'ClientData::fromJson + Origin::normalize fast path', static function () use ($clientDataJson): void {
    $clientData = ClientData::fromJson($clientDataJson);
    Origin::normalize($clientData->origin);
});

$runBench('webauthn_authdata_parse_registration', 'webauthn', 'AuthenticatorData::parseRegistration with embedded COSE key', static function () use ($authDataRegistration, $decoder): void {
    AuthenticatorData::parseRegistration($authDataRegistration, $decoder);
});

$runBench('webauthn_authdata_parse_authentication', 'webauthn', 'AuthenticatorData::parseAuthentication header fast path', static function () use ($authDataAuthentication, $decoder): void {
    AuthenticatorData::parseAuthentication($authDataAuthentication, $decoder);
});

$beginRegistrationStore = new InMemoryChallengeStore($clock);
$beginRegistrationManager = new WebAuthnManager($options, new InMemoryCredentialStore($clock), $beginRegistrationStore);
$beginRegistrationCounter = 0;
$runBench('webauthn_begin_registration', 'webauthn', 'WebAuthnManager::beginRegistration options + challenge store', static function () use (&$beginRegistrationCounter, &$beginRegistrationStore, &$beginRegistrationManager, $options, $clock): void {
    if ((++$beginRegistrationCounter & 511) === 0) {
        $beginRegistrationStore = new InMemoryChallengeStore($clock);
        $beginRegistrationManager = new WebAuthnManager($options, new InMemoryCredentialStore($clock), $beginRegistrationStore);
    }

    $beginRegistrationManager->beginRegistration('user-1', 'alice', 'Alice');
});

$registrationChallengeData = new ChallengeData(
    challenge: $fixedChallenge,
    type: 'registration',
    rpId: 'example.com',
    userId: 'user-1',
    allowCredentials: null,
    createdAt: 1700000000,
    expiresAt: 1700000060,
    metadata: [
        'userName' => 'alice',
        'displayName' => 'Alice',
        'excludeCredentialIds' => [],
    ],
);
$registrationCredentialId = Base64Url::encode($credentialIdRaw);
$noneResponse = RegistrationResponse::fromArray(Authenticator::registrationResponse($credentialIdRaw, $clientDataCreate, $attestationNone, ['internal']));
$packedResponse = RegistrationResponse::fromArray(Authenticator::registrationResponse($credentialIdRaw, $clientDataCreate, $attestationPacked, ['internal']));

$finishRegistrationCredentialStore = new InMemoryCredentialStore($clock);
$finishRegistrationChallengeStore = new InMemoryChallengeStore($clock);
$finishRegistrationManager = new WebAuthnManager($options, $finishRegistrationCredentialStore, $finishRegistrationChallengeStore);

$runBench('webauthn_finish_registration_none', 'webauthn', 'finishRegistration none attestation with prebuilt valid response (challenge seeded per op)', static function () use ($finishRegistrationManager, $finishRegistrationCredentialStore, $finishRegistrationChallengeStore, $registrationChallengeData, $registrationCredentialId, $noneResponse): void {
    $finishRegistrationChallengeStore->store($registrationChallengeData->challenge, $registrationChallengeData, 60);
    $finishRegistrationManager->finishRegistration($noneResponse);
    $finishRegistrationCredentialStore->delete($registrationCredentialId);
});

$runBench('webauthn_finish_registration_packed_self', 'webauthn', 'finishRegistration packed self-attestation with prebuilt valid response', static function () use ($finishRegistrationManager, $finishRegistrationCredentialStore, $finishRegistrationChallengeStore, $registrationChallengeData, $registrationCredentialId, $packedResponse): void {
    $finishRegistrationChallengeStore->store($registrationChallengeData->challenge, $registrationChallengeData, 60);
    $finishRegistrationManager->finishRegistration($packedResponse);
    $finishRegistrationCredentialStore->delete($registrationCredentialId);
});

$runBench('webauthn_e2e_registration_none', 'webauthn', 'beginRegistration + finishRegistration none with dynamically built response', static function () use ($clock, $options, $ecKey, $fixedChallenge, $credentialIdRaw, $authDataRegistration, $attestationNone): void {
    static $counter = 0;
    static $manager = null;
    static $store = null;
    static $challengeStore = null;

    if ($manager === null || (++$counter & 511) === 0) {
        $store = new InMemoryCredentialStore($clock);
        $challengeStore = new InMemoryChallengeStore($clock);
        $manager = new WebAuthnManager($options, $store, $challengeStore);
    }

    $registration = $manager->beginRegistration('user-1', 'alice', 'Alice');
    $clientData = Authenticator::clientData('webauthn.create', $registration->challenge);
    $response = RegistrationResponse::fromArray(Authenticator::registrationResponse(
        $credentialIdRaw,
        $clientData,
        $attestationNone,
        ['internal'],
    ));
    $credential = $manager->finishRegistration($response);
    $store->delete($credential->credentialId);
});

$beginAuthStore = new InMemoryChallengeStore($clock);
$beginAuthManager = new WebAuthnManager($options, new InMemoryCredentialStore($clock), $beginAuthStore);
$beginAuthCounter = 0;
$runBench('webauthn_begin_authentication', 'webauthn', 'WebAuthnManager::beginAuthentication options + challenge store', static function () use (&$beginAuthCounter, &$beginAuthStore, &$beginAuthManager, $options, $clock): void {
    if ((++$beginAuthCounter & 511) === 0) {
        $beginAuthStore = new InMemoryChallengeStore($clock);
        $beginAuthManager = new WebAuthnManager($options, new InMemoryCredentialStore($clock), $beginAuthStore);
    }

    $beginAuthManager->beginAuthentication('user-1');
});

$authCredentialStore = new InMemoryCredentialStore($clock);
$authCredential = new Credential(
    credentialId: $registrationCredentialId,
    userId: 'user-1',
    publicKeyCose: $ecCoseB64,
    signCount: 0,
);
$authCredentialStore->save($authCredential);
$authChallengeData = new ChallengeData(
    challenge: $fixedChallenge,
    type: 'authentication',
    rpId: 'example.com',
    userId: null,
    allowCredentials: null,
    createdAt: 1700000000,
    expiresAt: 1700000060,
);
$authResponse = AuthenticationResponse::fromArray(Authenticator::authenticationResponse(
    $credentialIdRaw,
    $clientDataGet,
    $authDataAuthentication,
    $ecKey,
));
$runBench('webauthn_finish_authentication', 'webauthn', 'finishAuthentication ES256 with prebuilt valid response (challenge seeded per op)', static function () use ($options, $clock, $authCredentialStore, $authChallengeData, $authResponse): void {
    $challengeStore = new InMemoryChallengeStore($clock);
    $challengeStore->store($authChallengeData->challenge, $authChallengeData, 60);
    (new WebAuthnManager($options, $authCredentialStore, $challengeStore))->finishAuthentication($authResponse);
});
