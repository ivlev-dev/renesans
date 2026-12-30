<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Controller\ApiController;
use App\Entity\User;
use App\Provider\OrmUserProvider;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\PasskeyException;
use Renesans\Auth\PasskeyLoginService;
use Renesans\WebAuthn\CborDecoder;
use Renesans\WebAuthn\CredentialStoreInterface;
use Renesans\WebAuthn\Internal\AuthenticatorData;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\RegistrationResponse;
use Renesans\WebAuthn\WebAuthnException;
use Renesans\WebAuthn\WebAuthnOptions;

final class PasskeyController extends ApiController
{
    public function __construct(
        private readonly PasskeyLoginService $passkeys,
        private readonly OrmUserProvider $users,
        private readonly CredentialStoreInterface $credentials,
        private readonly WebAuthnOptions $webauthnOptions,
    ) {
    }

    public function registerOptions(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->requireUser($request);

        if ($user instanceof ResponseInterface) {
            return $user;
        }

        $options = $this->passkeys->beginRegistrationForUser($user);

        return $this->json($options->toArray());
    }

    public function registerVerify(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->requireAuthenticated($request);

        if ($context instanceof ResponseInterface) {
            return $context;
        }

        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $payload = $this->responsePayload($input);
        $candidateCredentialId = $this->candidateCredentialId($payload);
        $candidateExisted = $candidateCredentialId !== null
            && $this->credentials->findByCredentialId($candidateCredentialId) !== null;

        try {
            $credential = $this->passkeys->finishRegistrationFromJson($payload);
        } catch (WebAuthnException|PasskeyException|InvalidArgumentException) {
            if ($candidateCredentialId !== null && !$candidateExisted) {
                $this->credentials->delete($candidateCredentialId);
            }

            return $this->error('passkey_registration_failed', 400, 'Passkey registration failed.');
        }

        $contextUserId = $context->id();

        if ($contextUserId === null || $credential->userId !== $contextUserId) {
            $this->credentials->delete($credential->credentialId);

            return $this->error('passkey_registration_failed', 400, 'Passkey registration failed.');
        }

        return $this->json([
            'credential_id' => $credential->credentialId,
            'user_id' => $credential->userId,
            'transports' => $credential->transports,
            'sign_count' => $credential->signCount,
            'aaguid' => $credential->aaguid,
            'created_at' => $this->formatTimestamp($credential->createdAt),
        ], 201);
    }

    public function loginOptions(ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $email = $input['email'] ?? null;
        $userId = null;

        if ($email !== null && $email !== '') {
            if (!is_string($email)) {
                return $this->error('validation_failed', 422, 'The given data was invalid.', [
                    'email' => ['Email must be a string.'],
                ]);
            }

            $user = $this->users->findByEmail($email);
            $userId = $user instanceof User ? $user->getAuthIdentifier() : null;
        }

        // Unknown emails get the same discoverable authentication options as an
        // omitted email, so the endpoint does not reveal account existence.
        $options = $this->passkeys->beginAuthentication($userId);

        return $this->json($options->toArray());
    }

    public function loginVerify(ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $remember = $input['remember'] ?? false;

        if (!is_bool($remember)) {
            return $this->error('validation_failed', 422, 'The given data was invalid.', [
                'remember' => ['Remember must be a boolean.'],
            ]);
        }

        $payload = $this->responsePayload($input);

        try {
            $result = $this->passkeys->finishAuthenticationFromJson($request, $payload, $remember);
        } catch (WebAuthnException|PasskeyException) {
            return $this->error('passkey_authentication_failed', 401, 'Passkey authentication failed.');
        } catch (InvalidArgumentException) {
            return $this->error('invalid_request', 400, 'Invalid passkey request.');
        }

        if ($this->webauthnOptions->userVerification === 'required' && !$result->credential->userVerified) {
            return $this->error('passkey_authentication_failed', 401, 'Passkey authentication failed.');
        }

        return $this->json([
            'user' => $this->userPayload($result->user()),
            'remember' => $result->remember(),
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function responsePayload(array $input): array
    {
        $response = $input['response'] ?? null;

        if (is_array($response)) {
            return $this->normalizeStringKeys($response);
        }

        return $input;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>
     */
    private function normalizeStringKeys(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function candidateCredentialId(array $payload): ?string
    {
        try {
            $response = RegistrationResponse::fromArray($payload);
            $decoder = new CborDecoder(maxDepth: 32, maxBytes: 1048576);
            $attestation = $decoder->decode(Base64Url::decode($response->attestationObject));

            if (!is_array($attestation) || !is_string($attestation['authData'] ?? null)) {
                return null;
            }

            $authData = AuthenticatorData::parseRegistration($attestation['authData'], $decoder);

            return $authData->credentialId === null
                ? null
                : Base64Url::encode($authData->credentialId);
        } catch (\Throwable) {
            return null;
        }
    }
}
