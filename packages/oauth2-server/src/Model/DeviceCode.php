<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

use InvalidArgumentException;

final readonly class DeviceCode
{
    public function __construct(
        public string $deviceCode,
        public string $userCode,
        public DeviceAuthorization $authorization,
        public int $expiresIn,
        public int $interval,
        public string $verificationUri,
        public string $verificationUriComplete,
    ) {
        if ($this->deviceCode === '') {
            throw new InvalidArgumentException('Device code must not be empty');
        }

        if ($this->userCode === '') {
            throw new InvalidArgumentException('User code must not be empty');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'device_code' => $this->deviceCode,
            'user_code' => $this->userCode,
            'verification_uri' => $this->verificationUri,
            'verification_uri_complete' => $this->verificationUriComplete,
            'expires_in' => $this->expiresIn,
            'interval' => $this->interval,
        ];
    }
}
