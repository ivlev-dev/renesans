<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use Closure;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use Renesans\WebAuthn\Internal\AuthenticatorData;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\Internal\ClientData;
use Renesans\WebAuthn\Internal\Der;
use Renesans\WebAuthn\Internal\Origin;

class WebAuthnManager
{
    private const PUB_KEY_CRED_PARAMS = [
        ['type' => 'public-key', 'alg' => -7],
        ['type' => 'public-key', 'alg' => -35],
        ['type' => 'public-key', 'alg' => -36],
        ['type' => 'public-key', 'alg' => -8],
        ['type' => 'public-key', 'alg' => -257],
    ];

    private const MAX_CACHED_COSE_KEYS = 128;

    private readonly CborDecoder $cborDecoder;

    private readonly string $expectedRpIdHash;

    /**
     * @var array<string, true>
     */
    private readonly array $allowedOriginMap;

    /**
     * @var array<string, CoseKey>
     */
    private array $coseKeyCache = [];

    /**
     * @var (Closure(list<string>, array<string, mixed>): bool)|null
     */
    private readonly ?Closure $x5cValidator;

    /**
     * @param (Closure(list<string>, array<string, mixed>): bool)|null $x5cValidator
     */
    public function __construct(
        private readonly WebAuthnOptions $options,
        private readonly CredentialStoreInterface $credentialStore,
        private readonly ChallengeStoreInterface $challengeStore,
        ?Closure $x5cValidator = null,
    ) {
        $this->cborDecoder = new CborDecoder(maxDepth: 32, maxBytes: 1048576);
        $this->x5cValidator = $x5cValidator;
        $this->expectedRpIdHash = hash('sha256', $this->options->rpId, true);
        $allowedOriginMap = [];

        foreach ($this->options->allowedOrigins as $origin) {
            $allowedOriginMap[$origin] = true;
        }

        $this->allowedOriginMap = $allowedOriginMap;
    }

    public function options(): WebAuthnOptions
    {
        return $this->options;
    }

    /**
     * @param list<string>|null $excludeCredentialIds
     */
    public function beginRegistration(
        WebAuthnUser|string $userId,
        string $userName = '',
        string $displayName = '',
        ?array $excludeCredentialIds = [],
    ): RegistrationOptions {
        if ($userId instanceof WebAuthnUser) {
            $resolvedUserId = $userId->userId;
            $resolvedUserName = $userName !== '' ? $userName : $userId->userName;
            $resolvedDisplayName = $displayName !== '' ? $displayName : $userId->displayName;
        } else {
            $resolvedUserId = $userId;
            $resolvedUserName = $userName;
            $resolvedDisplayName = $displayName;
        }

        if ($resolvedUserId === '') {
            throw new InvalidArgumentException('User ID must not be empty.');
        }

        if ($resolvedUserName === '') {
            throw new InvalidArgumentException('User name must not be empty.');
        }

        if ($resolvedDisplayName === '') {
            throw new InvalidArgumentException('Display name must not be empty.');
        }

        $excluded = self::normalizeCredentialIds($excludeCredentialIds ?? []);
        $challenge = Base64Url::encode(random_bytes($this->challengeLength()));
        $now = $this->now();
        $ttl = $this->challengeTtl();

        $this->challengeStore->store(
            $challenge,
            new ChallengeData(
                challenge: $challenge,
                type: 'registration',
                rpId: $this->options->rpId,
                userId: $resolvedUserId,
                allowCredentials: null,
                createdAt: $now,
                expiresAt: $now + $ttl,
                metadata: [
                    'userName' => $resolvedUserName,
                    'displayName' => $resolvedDisplayName,
                    'excludeCredentialIds' => $excluded,
                ],
            ),
            $ttl,
        );

        $excludeCredentials = [];

        foreach ($excluded as $credentialId) {
            $excludeCredentials[] = ['type' => 'public-key', 'id' => $credentialId];
        }

        $publicKey = [
            'rp' => [
                'id' => $this->options->rpId,
                'name' => $this->options->rpName,
            ],
            'user' => [
                'id' => Base64Url::encode($resolvedUserId),
                'name' => $resolvedUserName,
                'displayName' => $resolvedDisplayName,
            ],
            'challenge' => $challenge,
            'pubKeyCredParams' => self::PUB_KEY_CRED_PARAMS,
            'timeout' => $this->options->timeout,
            'attestation' => $this->options->attestation,
            'authenticatorSelection' => [
                'residentKey' => $this->options->residentKey,
                'requireResidentKey' => $this->options->residentKey === 'required',
                'userVerification' => $this->options->userVerification,
            ],
            'excludeCredentials' => $excludeCredentials,
        ];

        return new RegistrationOptions($challenge, $publicKey);
    }

    public function finishRegistration(RegistrationResponse $response): RegisteredCredential
    {
        if (strlen($response->clientDataJSON) > 100000 || strlen($response->attestationObject) > 1500000) {
            throw new RegistrationException('Registration response exceeds the allowed size.');
        }

        $clientDataRaw = $this->decodeBase64Url($response->clientDataJSON, 'clientDataJSON', InvalidClientDataException::class);
        $clientData = ClientData::fromJson($clientDataRaw);
        $challengeData = $this->consumeClientChallenge($clientData, 'registration');
        $now = $this->now();
        $this->validateClientData($clientData, 'webauthn.create');

        $challengeUserId = $challengeData->userId;

        if ($challengeUserId === null || $challengeUserId === '') {
            throw new ChallengeException('Registration challenge has no user ID.');
        }

        $attestationCbor = $this->decodeBase64Url($response->attestationObject, 'attestationObject', RegistrationException::class);

        try {
            $attestation = $this->cborDecoder->decode($attestationCbor);
        } catch (CborException $exception) {
            throw new RegistrationException('Attestation object is not valid CBOR: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($attestation) || ($attestation !== [] && array_is_list($attestation))) {
            throw new RegistrationException('Attestation object must be a CBOR map.');
        }

        $fmt = $attestation['fmt'] ?? null;
        $attStmt = $attestation['attStmt'] ?? null;
        $authDataRaw = $attestation['authData'] ?? null;

        if (!is_string($fmt) || $fmt === '') {
            throw new RegistrationException('Attestation object fmt is missing or invalid.');
        }

        if (!is_array($attStmt)) {
            throw new RegistrationException('Attestation object attStmt is missing or invalid.');
        }

        if (!is_string($authDataRaw) || $authDataRaw === '') {
            throw new RegistrationException('Attestation object authData is missing or invalid.');
        }

        $authData = AuthenticatorData::parseRegistration($authDataRaw, $this->cborDecoder);
        $this->validateAuthenticatorData($authData);

        $credentialIdRaw = $authData->credentialId;
        $coseKeyBytes = $authData->coseKeyBytes;
        $aaguid = $authData->aaguid;

        if ($credentialIdRaw === null || $coseKeyBytes === null || $aaguid === null) {
            throw new InvalidAuthenticatorDataException('Registration authenticatorData is missing credential data.');
        }

        try {
            $coseKey = CoseKey::fromCbor($coseKeyBytes);
        } catch (CoseException $exception) {
            throw new InvalidAuthenticatorDataException('Credential public key is invalid: ' . $exception->getMessage(), 0, $exception);
        }

        $credentialId = Base64Url::encode($credentialIdRaw);
        $excluded = $challengeData->metadata['excludeCredentialIds'] ?? [];

        if (is_array($excluded) && in_array($credentialId, $excluded, true)) {
            throw new RegistrationException('Credential is excluded from registration.');
        }

        $clientDataHash = hash('sha256', $clientDataRaw, true);
        $this->verifyAttestation($fmt, $attStmt, $authDataRaw, $clientDataHash, $coseKey);

        if ($this->credentialStore->findByCredentialId($credentialId) !== null) {
            throw new RegistrationException('Credential is already registered.');
        }

        $metadata = $challengeData->metadata;
        $userName = is_string($metadata['userName'] ?? null) ? $metadata['userName'] : '';
        $displayName = is_string($metadata['displayName'] ?? null) ? $metadata['displayName'] : '';
        $created = new RegisteredCredential(
            credentialId: $credentialId,
            userId: $challengeUserId,
            publicKeyCose: $coseKey->toBase64Url(),
            userName: $userName,
            displayName: $displayName,
            signCount: $authData->signCount,
            aaguid: bin2hex($aaguid),
            transports: array_values(array_unique($response->transports)),
            createdAt: $now,
            updatedAt: $now,
            backupEligible: $authData->backupEligible(),
            backupState: $authData->backupState(),
        );

        if ($this->credentialStore instanceof AtomicCredentialStoreInterface) {
            if (!$this->credentialStore->saveIfAbsent($created)) {
                throw new RegistrationException('Credential is already registered.');
            }
        } else {
            $this->credentialStore->save($created);
        }

        return $created;
    }

    /**
     * @param string|array<string, mixed> $json
     */
    public function finishRegistrationFromJson(string|array $json): RegisteredCredential
    {
        $response = is_string($json) ? RegistrationResponse::fromJson($json) : RegistrationResponse::fromArray($json);

        return $this->finishRegistration($response);
    }

    /**
     * @param list<string>|null $allowCredentialIds
     */
    public function beginAuthentication(?string $userId = null, ?array $allowCredentialIds = null): AuthenticationOptions
    {
        if ($userId === '') {
            throw new InvalidArgumentException('User ID must not be empty.');
        }

        try {
            $requested = $allowCredentialIds === null ? null : self::normalizeCredentialIds($allowCredentialIds);
        } catch (InvalidArgumentException $exception) {
            throw new AuthenticationException('Invalid allowCredentialIds: ' . $exception->getMessage(), 0, $exception);
        }

        $resolvedAllowCredentials = null;

        if ($userId !== null) {
            $owned = [];

            foreach ($this->credentialStore->findByUserId($userId) as $credential) {
                $owned[] = $credential->credentialId;
            }

            if ($requested === null) {
                $resolvedAllowCredentials = $owned;
            } else {
                $resolvedAllowCredentials = array_values(array_intersect($requested, $owned));
            }
        } elseif ($requested !== null && $requested !== []) {
            $resolvedAllowCredentials = $requested;
        }

        $challenge = Base64Url::encode(random_bytes($this->challengeLength()));
        $now = $this->now();
        $ttl = $this->challengeTtl();

        $this->challengeStore->store(
            $challenge,
            new ChallengeData(
                challenge: $challenge,
                type: 'authentication',
                rpId: $this->options->rpId,
                userId: $userId,
                allowCredentials: $resolvedAllowCredentials,
                createdAt: $now,
                expiresAt: $now + $ttl,
            ),
            $ttl,
        );

        $allowCredentials = [];

        foreach ($resolvedAllowCredentials ?? [] as $credentialId) {
            $allowCredentials[] = ['type' => 'public-key', 'id' => $credentialId];
        }

        $publicKey = [
            'challenge' => $challenge,
            'rpId' => $this->options->rpId,
            'timeout' => $this->options->timeout,
            'userVerification' => $this->options->userVerification,
            'allowCredentials' => $allowCredentials,
        ];

        return new AuthenticationOptions($challenge, $publicKey);
    }

    public function finishAuthentication(AuthenticationResponse $response): AuthenticatedCredential
    {
        if (
            strlen($response->clientDataJSON) > 100000
            || strlen($response->authenticatorData) > 100000
            || strlen($response->signature) > 100000
        ) {
            throw new AuthenticationException('Authentication response exceeds the allowed size.');
        }

        $clientDataRaw = $this->decodeBase64Url($response->clientDataJSON, 'clientDataJSON', InvalidClientDataException::class);
        $clientData = ClientData::fromJson($clientDataRaw);
        $challengeData = $this->consumeClientChallenge($clientData, 'authentication');
        $now = $this->now();
        $this->validateClientData($clientData, 'webauthn.get');

        $rawId = $this->decodeBase64Url($response->credentialId, 'credentialId', AuthenticationException::class);

        if ($rawId === '') {
            throw new AuthenticationException('Authentication response credentialId must not be empty.');
        }

        $credentialId = Base64Url::encode($rawId);
        $credential = $this->credentialStore->findByCredentialId($credentialId);

        if ($credential === null) {
            throw new CredentialNotFoundException('Credential is not registered.');
        }

        if ($challengeData->allowCredentials !== null && !in_array($credentialId, $challengeData->allowCredentials, true)) {
            throw new CredentialNotFoundException('Credential is not allowed for this challenge.');
        }

        $challengeUserId = $challengeData->userId;
        $userHandle = null;

        if ($response->userHandle !== null) {
            $userHandle = $this->decodeBase64Url($response->userHandle, 'userHandle', AuthenticationException::class);

            if ($userHandle === '') {
                throw new AuthenticationException('Authentication response userHandle must not be empty.');
            }

            if (!hash_equals($credential->userId, $userHandle)) {
                throw new AuthenticationException('userHandle does not match the credential user.');
            }
        }

        if ($challengeUserId !== null && !hash_equals($challengeUserId, $credential->userId)) {
            throw new AuthenticationException('Credential does not belong to the challenged user.');
        }

        $authDataRaw = $this->decodeBase64Url($response->authenticatorData, 'authenticatorData', AuthenticationException::class);
        $authData = AuthenticatorData::parseAuthentication($authDataRaw, $this->cborDecoder);
        $this->validateAuthenticatorData($authData);

        $signature = $this->decodeBase64Url($response->signature, 'signature', AuthenticationException::class);

        if ($signature === '') {
            throw new AuthenticationException('Authentication response signature must not be empty.');
        }

        try {
            $coseKey = $this->coseKeyFor($credential->publicKeyCose);
        } catch (CoseException $exception) {
            throw new AuthenticationException('Stored credential public key is invalid: ' . $exception->getMessage(), 0, $exception);
        }

        $signedData = $authDataRaw . hash('sha256', $clientDataRaw, true);

        if (!$coseKey->verify($signature, $signedData)) {
            throw new AuthenticationException('Authenticator signature verification failed.');
        }

        $storedSignCount = $credential->signCount;
        $newSignCount = $authData->signCount;

        if ($storedSignCount > 0 && $newSignCount <= $storedSignCount) {
            throw new CredentialCloneDetectedException('Authenticator signCount did not increase; the credential may be cloned.');
        }

        $updatedCredential = $credential;

        if ($newSignCount > $storedSignCount) {
            $this->credentialStore->updateSignCount($credentialId, $newSignCount);
            $updatedCredential = $credential->withSignCount($newSignCount, $now);
        }

        return new AuthenticatedCredential(
            credential: $updatedCredential,
            userId: $updatedCredential->userId,
            newSignCount: $newSignCount,
            userVerified: $authData->userVerified(),
            backupEligible: $authData->backupEligible(),
            backupState: $authData->backupState(),
        );
    }

    /**
     * @param string|array<string, mixed> $json
     */
    public function finishAuthenticationFromJson(string|array $json): AuthenticatedCredential
    {
        $response = is_string($json) ? AuthenticationResponse::fromJson($json) : AuthenticationResponse::fromArray($json);

        return $this->finishAuthentication($response);
    }

    private function validateClientData(ClientData $clientData, string $expectedType): void
    {
        if ($clientData->type !== $expectedType) {
            throw new InvalidClientDataException('clientDataJSON type must be ' . $expectedType . '.');
        }

        if ($clientData->crossOrigin) {
            throw new InvalidClientDataException('Cross-origin WebAuthn ceremonies are not allowed.');
        }

        if (!isset($this->allowedOriginMap[$clientData->origin])) {
            try {
                $origin = Origin::normalize($clientData->origin);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidClientDataException('clientDataJSON origin is invalid: ' . $exception->getMessage(), 0, $exception);
            }

            if (!isset($this->allowedOriginMap[$origin])) {
                throw new InvalidClientDataException('clientDataJSON origin is not allowed.');
            }
        }
    }

    private function coseKeyFor(string $publicKeyCose): CoseKey
    {
        if (isset($this->coseKeyCache[$publicKeyCose])) {
            return $this->coseKeyCache[$publicKeyCose];
        }

        $coseKey = CoseKey::fromBase64Url($publicKeyCose);

        if (count($this->coseKeyCache) >= self::MAX_CACHED_COSE_KEYS) {
            unset($this->coseKeyCache[array_key_first($this->coseKeyCache)]);
        }

        $this->coseKeyCache[$publicKeyCose] = $coseKey;

        return $coseKey;
    }

    private function consumeClientChallenge(ClientData $clientData, string $expectedType): ChallengeData
    {
        $challengeBytes = $this->decodeBase64Url($clientData->challenge, 'clientDataJSON challenge', InvalidClientDataException::class);

        if ($challengeBytes === '') {
            throw new InvalidClientDataException('clientDataJSON challenge must not be empty.');
        }

        $canonicalChallenge = Base64Url::encode($challengeBytes);
        $challengeData = $this->challengeStore->consume($canonicalChallenge, $this->now());

        if ($challengeData === null) {
            throw new ChallengeException('Challenge is unknown, expired, or already used.');
        }

        if ($challengeData->type !== $expectedType) {
            throw new ChallengeException('Challenge type does not match the ceremony.');
        }

        if (!hash_equals($this->options->rpId, $challengeData->rpId)) {
            throw new ChallengeException('Challenge rpId does not match the configured rpId.');
        }

        if (!hash_equals($canonicalChallenge, $challengeData->challenge)) {
            try {
                $expectedBytes = Base64Url::decode($challengeData->challenge);
            } catch (InvalidArgumentException $exception) {
                throw new ChallengeException('Stored challenge is malformed.', 0, $exception);
            }

            if (!hash_equals($expectedBytes, $challengeBytes)) {
                throw new ChallengeException('Challenge mismatch.');
            }
        }

        return $challengeData;
    }

    private function validateAuthenticatorData(AuthenticatorData $authData): void
    {
        if (!hash_equals($this->expectedRpIdHash, $authData->rpIdHash)) {
            throw new InvalidAuthenticatorDataException('Authenticator rpIdHash does not match the configured rpId.');
        }

        if (!$authData->userPresent()) {
            throw new InvalidAuthenticatorDataException('User presence flag is required.');
        }

        if ($this->options->userVerification === 'required' && !$authData->userVerified()) {
            throw new InvalidAuthenticatorDataException('User verification is required.');
        }
    }

    /**
     * @param array<mixed, mixed> $attStmt
     */
    private function verifyAttestation(
        string $fmt,
        array $attStmt,
        string $authDataRaw,
        string $clientDataHash,
        CoseKey $credentialKey,
    ): void {
        if ($fmt === 'none') {
            if ($attStmt !== []) {
                throw new UnsupportedAttestationException('Attestation format none must have an empty attStmt.');
            }

            return;
        }

        if ($fmt !== 'packed') {
            throw new UnsupportedAttestationException('Unsupported attestation format: ' . $fmt . '.');
        }

        $alg = $attStmt['alg'] ?? null;
        $signature = $attStmt['sig'] ?? null;

        if (!is_int($alg) || !is_string($signature) || $signature === '') {
            throw new UnsupportedAttestationException('Packed attestation requires integer alg and non-empty sig.');
        }

        if (!CoseKey::isSupportedAlgorithm($alg)) {
            throw new UnsupportedAttestationException('Unsupported packed attestation algorithm: ' . $alg . '.');
        }

        if (array_key_exists('ecdaaKeyId', $attStmt)) {
            throw new UnsupportedAttestationException('ECDAA attestation is not supported.');
        }

        $signedData = $authDataRaw . $clientDataHash;

        if (array_key_exists('x5c', $attStmt)) {
            $x5c = $attStmt['x5c'];

            if (!is_array($x5c) || $x5c === [] || !array_is_list($x5c)) {
                throw new UnsupportedAttestationException('Packed attestation x5c must be a non-empty list of DER certificates.');
            }

            $pems = [];

            foreach ($x5c as $der) {
                if (!is_string($der) || $der === '') {
                    throw new UnsupportedAttestationException('Packed attestation x5c contains an invalid certificate.');
                }

                $pems[] = Der::certificatePem($der);
            }

            // Invalid key/certificate material is expected input; failure is reported via false.
            $certificate = @openssl_x509_read($pems[0]);

            if (!$certificate instanceof OpenSSLCertificate) {
                throw new UnsupportedAttestationException('Packed attestation leaf certificate is not valid X.509.');
            }

            // Invalid key/certificate material is expected input; failure is reported via false.
            $leafKey = @openssl_pkey_get_public($certificate);

            if (!$leafKey instanceof OpenSSLAsymmetricKey) {
                throw new UnsupportedAttestationException('Packed attestation leaf certificate public key is invalid.');
            }

            $digest = CoseKey::opensslAlgorithm($alg);

            if ($digest === null) {
                throw new UnsupportedAttestationException('This packed attestation algorithm is not supported with x5c.');
            }

            // Invalid key/certificate material is expected input; failure is reported via false.
            if (@openssl_verify($signedData, $signature, $leafKey, $digest) !== 1) {
                throw new UnsupportedAttestationException('Packed attestation signature verification with the leaf certificate failed.');
            }

            if ($this->x5cValidator === null) {
                if (!$this->options->allowUnverifiedX5c) {
                    throw new UnsupportedAttestationException(
                        'Packed attestation x5c requires an explicit x5cValidator for certificate chain verification.',
                    );
                }

                return;
            }

            if (($this->x5cValidator)($pems, $attStmt) !== true) {
                throw new UnsupportedAttestationException('Packed attestation certificate chain was rejected.');
            }

            return;
        }

        if ($alg !== $credentialKey->alg()) {
            throw new UnsupportedAttestationException('Packed self-attestation algorithm does not match the credential key.');
        }

        if (!$credentialKey->verify($signature, $signedData)) {
            throw new UnsupportedAttestationException('Packed self-attestation signature verification failed.');
        }
    }

    /**
     * @param array<mixed> $ids
     * @return list<string>
     */
    private static function normalizeCredentialIds(array $ids): array
    {
        $result = [];
        $seen = [];

        foreach ($ids as $id) {
            if (!is_string($id) || $id === '') {
                throw new InvalidArgumentException('Credential IDs must be non-empty base64url strings.');
            }

            try {
                $decoded = Base64Url::decode($id);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Credential ID is not valid base64url.', 0, $exception);
            }

            $canonical = Base64Url::encode($decoded);

            if ($canonical === '' || $canonical !== $id) {
                throw new InvalidArgumentException('Credential IDs must be canonical unpadded base64url.');
            }

            if (!isset($seen[$canonical])) {
                $seen[$canonical] = true;
                $result[] = $canonical;
            }
        }

        return $result;
    }

    /**
     * @param class-string<WebAuthnException> $exceptionClass
     */
    private function decodeBase64Url(string $value, string $field, string $exceptionClass): string
    {
        try {
            return Base64Url::decode($value);
        } catch (InvalidArgumentException $exception) {
            throw new $exceptionClass($field . ' is not valid base64url.', 0, $exception);
        }
    }

    /**
     * @return int<1, max>
     */
    private function challengeLength(): int
    {
        $length = $this->options->challengeBytes;

        if ($length < 1) {
            throw new WebAuthnException('Configured challenge length must be positive.');
        }

        return $length;
    }

    private function challengeTtl(): int
    {
        return max(1, intdiv($this->options->timeout + 999, 1000));
    }

    private function now(): int
    {
        $clock = $this->options->clock;

        return $clock === null ? time() : $clock();
    }
}
