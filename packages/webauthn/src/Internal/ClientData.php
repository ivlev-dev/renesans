<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Internal;

use JsonException;
use Renesans\WebAuthn\InvalidClientDataException;

final readonly class ClientData
{
    public const MAX_BYTES = 65536;

    private function __construct(
        public string $type,
        public string $challenge,
        public string $origin,
        public bool $crossOrigin,
    ) {
    }

    public static function fromJson(string $json): self
    {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            throw new InvalidClientDataException('clientDataJSON is empty or exceeds the allowed size.');
        }

        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidClientDataException('clientDataJSON is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($data)) {
            throw new InvalidClientDataException('clientDataJSON must be a JSON object.');
        }

        $type = $data['type'] ?? null;
        $challenge = $data['challenge'] ?? null;
        $origin = $data['origin'] ?? null;

        if (!is_string($type) || $type === '') {
            throw new InvalidClientDataException('clientDataJSON type is missing or invalid.');
        }

        if (!is_string($challenge) || $challenge === '') {
            throw new InvalidClientDataException('clientDataJSON challenge is missing or invalid.');
        }

        if (!is_string($origin) || $origin === '') {
            throw new InvalidClientDataException('clientDataJSON origin is missing or invalid.');
        }

        $crossOrigin = array_key_exists('crossOrigin', $data) ? $data['crossOrigin'] : false;

        if (!is_bool($crossOrigin)) {
            throw new InvalidClientDataException('clientDataJSON crossOrigin must be a boolean.');
        }

        if (array_key_exists('tokenBinding', $data)) {
            $tokenBinding = $data['tokenBinding'];

            if (!is_array($tokenBinding) || !isset($tokenBinding['status']) || !is_string($tokenBinding['status'])) {
                throw new InvalidClientDataException('clientDataJSON tokenBinding is malformed.');
            }
        }

        return new self($type, $challenge, $origin, $crossOrigin);
    }
}
