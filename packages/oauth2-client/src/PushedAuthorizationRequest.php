<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use Renesans\OAuth2\Client\Exception\OAuth2ClientException;

final readonly class PushedAuthorizationRequest
{
    /**
     * @param array<string, mixed>|null $rawResponse
     */
    public function __construct(
        public string $requestUri,
        public int $expiresIn,
        public int $expiresAt,
        public ?string $authorizationUrl = null,
        public ?array $rawResponse = null,
    ) {
        if (trim($this->requestUri) === '') {
            throw new OAuth2ClientException('Pushed authorization response is missing request_uri');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromResponse(
        array $data,
        int $now = 0,
        ?string $authorizationUrl = null,
    ): self {
        $requestUri = $data['request_uri'] ?? null;

        if (!is_string($requestUri) || trim($requestUri) === '') {
            throw new OAuth2ClientException('Pushed authorization response is missing request_uri');
        }

        $expiresIn = $data['expires_in'] ?? null;

        if (!is_int($expiresIn) && !(is_string($expiresIn) && ctype_digit($expiresIn))) {
            throw new OAuth2ClientException('Pushed authorization response is missing expires_in');
        }

        $seconds = max(0, (int) $expiresIn);
        $resolvedNow = $now === 0 ? time() : $now;

        return new self($requestUri, $seconds, $resolvedNow + $seconds, $authorizationUrl, $data);
    }

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt <= ($now ?? time());
    }
}
