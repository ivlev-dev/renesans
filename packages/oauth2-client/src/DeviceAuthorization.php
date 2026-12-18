<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use Renesans\OAuth2\Client\Exception\OAuth2ClientException;

final readonly class DeviceAuthorization
{
    /**
     * @param array<string, mixed>|null $rawResponse
     */
    public function __construct(
        public string $deviceCode,
        public string $userCode,
        public string $verificationUri,
        public ?string $verificationUriComplete,
        public int $expiresIn,
        public int $interval,
        public int $expiresAt,
        public ?array $rawResponse = null,
    ) {
        if (trim($this->deviceCode) === '') {
            throw new OAuth2ClientException('Device authorization response is missing device_code');
        }

        if (trim($this->userCode) === '') {
            throw new OAuth2ClientException('Device authorization response is missing user_code');
        }

        if (trim($this->verificationUri) === '') {
            throw new OAuth2ClientException('Device authorization response is missing verification_uri');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromResponse(array $data, int $now = 0): self
    {
        $deviceCode = $data['device_code'] ?? null;
        $userCode = $data['user_code'] ?? null;
        $verificationUri = $data['verification_uri'] ?? null;
        $complete = $data['verification_uri_complete'] ?? null;
        $expiresIn = $data['expires_in'] ?? null;
        $interval = $data['interval'] ?? 5;

        if (!is_string($deviceCode) || trim($deviceCode) === '') {
            throw new OAuth2ClientException('Device authorization response is missing device_code');
        }

        if (!is_string($userCode) || trim($userCode) === '') {
            throw new OAuth2ClientException('Device authorization response is missing user_code');
        }

        if (!is_string($verificationUri) || trim($verificationUri) === '') {
            throw new OAuth2ClientException('Device authorization response is missing verification_uri');
        }

        if ($complete !== null && (!is_string($complete) || trim($complete) === '')) {
            throw new OAuth2ClientException('Device authorization verification_uri_complete must be a non-empty string');
        }

        if (!is_int($expiresIn) && !(is_string($expiresIn) && ctype_digit($expiresIn))) {
            throw new OAuth2ClientException('Device authorization response is missing expires_in');
        }

        $expiresSeconds = max(0, (int) $expiresIn);

        if (!is_int($interval) && !(is_string($interval) && ctype_digit($interval))) {
            throw new OAuth2ClientException('Device authorization interval must be a non-negative integer');
        }

        $resolvedNow = $now === 0 ? time() : $now;

        return new self(
            $deviceCode,
            $userCode,
            $verificationUri,
            $complete,
            $expiresSeconds,
            max(0, (int) $interval),
            $resolvedNow + $expiresSeconds,
            $data,
        );
    }

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt <= ($now ?? time());
    }

    public function getExpiresIn(?int $now = null): int
    {
        return max(0, $this->expiresAt - ($now ?? time()));
    }
}
