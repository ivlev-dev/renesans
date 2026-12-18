<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

use InvalidArgumentException;

final readonly class PushedAuthorizationRequest
{
    /**
     * @param array<string, string> $parameters
     */
    public function __construct(
        public string $requestUri,
        public string $clientId,
        public array $parameters,
        public int $expiresAt,
        public int $createdAt,
    ) {
        if ($this->requestUri === '') {
            throw new InvalidArgumentException('request_uri must not be empty');
        }

        if ($this->clientId === '') {
            throw new InvalidArgumentException('client_id must not be empty');
        }

        foreach ($this->parameters as $name => $value) {
            if ($name === '') {
                throw new InvalidArgumentException('Pushed authorization parameters must be string pairs');
            }
        }
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }
}
