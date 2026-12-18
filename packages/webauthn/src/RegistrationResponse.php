<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use InvalidArgumentException;
use JsonException;

final readonly class RegistrationResponse
{
    /**
     * @var list<string>
     */
    public array $transports;

    /**
     * @param array<mixed> $transports
     */
    public function __construct(
        public string $clientDataJSON,
        public string $attestationObject,
        array $transports = [],
    ) {
        if ($this->clientDataJSON === '') {
            throw new InvalidArgumentException('clientDataJSON must not be empty.');
        }

        if ($this->attestationObject === '') {
            throw new InvalidArgumentException('attestationObject must not be empty.');
        }

        foreach ($transports as $transport) {
            if (!is_string($transport) || $transport === '') {
                throw new InvalidArgumentException('transports must contain non-empty strings.');
            }
        }

        $this->transports = $transports === [] ? [] : array_values($transports);
    }

    /**
     * @param array<mixed, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $clientDataJSON = $data['clientDataJSON'] ?? null;
        $attestationObject = $data['attestationObject'] ?? null;
        $transports = $data['transports'] ?? [];

        if (!is_string($clientDataJSON) || $clientDataJSON === '') {
            throw new RegistrationException('Registration response clientDataJSON is missing or invalid.');
        }

        if (!is_string($attestationObject) || $attestationObject === '') {
            throw new RegistrationException('Registration response attestationObject is missing or invalid.');
        }

        if (!is_array($transports)) {
            throw new RegistrationException('Registration response transports must be an array.');
        }

        try {
            return new self($clientDataJSON, $attestationObject, $transports);
        } catch (InvalidArgumentException $exception) {
            throw new RegistrationException('Registration response is invalid: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RegistrationException('Registration response is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($data)) {
            throw new RegistrationException('Registration response JSON must be an object.');
        }

        return self::fromArray($data);
    }
}
