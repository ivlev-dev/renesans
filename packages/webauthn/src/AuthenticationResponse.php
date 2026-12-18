<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use InvalidArgumentException;
use JsonException;

final readonly class AuthenticationResponse
{
    public function __construct(
        public string $clientDataJSON,
        public string $authenticatorData,
        public string $signature,
        public string $credentialId,
        public ?string $userHandle = null,
    ) {
        if ($this->clientDataJSON === '') {
            throw new InvalidArgumentException('Authentication response clientDataJSON must not be empty.');
        }

        if ($this->authenticatorData === '') {
            throw new InvalidArgumentException('Authentication response authenticatorData must not be empty.');
        }

        if ($this->signature === '') {
            throw new InvalidArgumentException('Authentication response signature must not be empty.');
        }

        if ($this->credentialId === '') {
            throw new InvalidArgumentException('Authentication response credentialId must not be empty.');
        }
    }

    /**
     * @param array<mixed, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $clientDataJSON = $data['clientDataJSON'] ?? null;
        $authenticatorData = $data['authenticatorData'] ?? null;
        $signature = $data['signature'] ?? null;
        $credentialId = $data['credentialId'] ?? $data['rawId'] ?? null;
        $userHandle = $data['userHandle'] ?? null;

        if (!is_string($clientDataJSON) || $clientDataJSON === '') {
            throw new AuthenticationException('Authentication response clientDataJSON is missing or invalid.');
        }

        if (!is_string($authenticatorData) || $authenticatorData === '') {
            throw new AuthenticationException('Authentication response authenticatorData is missing or invalid.');
        }

        if (!is_string($signature) || $signature === '') {
            throw new AuthenticationException('Authentication response signature is missing or invalid.');
        }

        if (!is_string($credentialId) || $credentialId === '') {
            throw new AuthenticationException('Authentication response credentialId is missing or invalid.');
        }

        if ($userHandle !== null && !is_string($userHandle)) {
            throw new AuthenticationException('Authentication response userHandle must be a string or null.');
        }

        return new self($clientDataJSON, $authenticatorData, $signature, $credentialId, $userHandle);
    }

    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new AuthenticationException('Authentication response is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($data)) {
            throw new AuthenticationException('Authentication response JSON must be an object.');
        }

        return self::fromArray($data);
    }
}
