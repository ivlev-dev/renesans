<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use InvalidArgumentException;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;

final readonly class OAuth2Token
{
    /**
     * @param list<string> $scopes
     * @param array<string, mixed>|null $rawResponse
     */
    public function __construct(
        public string $accessToken,
        public string $tokenType = 'Bearer',
        public ?string $refreshToken = null,
        public ?int $expiresAt = null,
        public array $scopes = [],
        public ?array $rawResponse = null,
    ) {
        if (trim($accessToken) === '') {
            throw new InvalidArgumentException('Access token must not be empty');
        }

        self::validateScopes($scopes);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $fallbackScopes
     */
    public static function fromResponse(array $data, ?int $now = null, array $fallbackScopes = []): self
    {
        $accessToken = $data['access_token'] ?? null;

        if (!is_string($accessToken) || trim($accessToken) === '') {
            throw new OAuth2ClientException('OAuth2 token response is missing access_token');
        }

        $tokenType = $data['token_type'] ?? null;
        $tokenType = is_string($tokenType) && $tokenType !== '' ? $tokenType : 'Bearer';

        $refreshToken = $data['refresh_token'] ?? null;
        $refreshToken = is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null;

        $expiresAt = null;
        $expiresIn = $data['expires_in'] ?? null;
        if ((is_int($expiresIn) || is_float($expiresIn) || is_string($expiresIn)) && is_numeric($expiresIn)) {
            $expiresAt = ($now ?? time()) + max(0, (int) $expiresIn);
        }

        $scopes = self::normalizeScopes($data['scope'] ?? null);
        if ($scopes === [] && $fallbackScopes !== []) {
            $scopes = $fallbackScopes;
        }

        return new self($accessToken, $tokenType, $refreshToken, $expiresAt, $scopes, $data);
    }

    public function getExpiresIn(?int $now = null): ?int
    {
        if ($this->expiresAt === null) {
            return null;
        }

        $current = $now ?? time();

        return max(0, $this->expiresAt - $current);
    }

    public function isExpired(?int $now = null, int $leeway = 0): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        $current = $now ?? time();

        return $current + $leeway >= $this->expiresAt;
    }

    public function hasRefreshToken(): bool
    {
        return $this->refreshToken !== null && $this->refreshToken !== '';
    }

    public function withAccessToken(string $accessToken, ?int $expiresAt = null): self
    {
        return new self(
            $accessToken,
            $this->tokenType,
            $this->refreshToken,
            $expiresAt,
            $this->scopes,
            $this->rawResponse,
        );
    }

    public function withRefreshToken(?string $refreshToken): self
    {
        return new self(
            $this->accessToken,
            $this->tokenType,
            $refreshToken,
            $this->expiresAt,
            $this->scopes,
            $this->rawResponse,
        );
    }

    /**
     * @param list<string> $scopes
     */
    public function withScopes(array $scopes): self
    {
        return new self(
            $this->accessToken,
            $this->tokenType,
            $this->refreshToken,
            $this->expiresAt,
            $scopes,
            $this->rawResponse,
        );
    }

    /**
     * @param list<string>|null $scopes
     * @param array<string, mixed>|null $rawResponse
     */
    public function withTokens(
        string $accessToken,
        ?string $refreshToken = null,
        ?int $expiresAt = null,
        ?string $tokenType = null,
        ?array $scopes = null,
        ?array $rawResponse = null,
    ): self {
        return new self(
            $accessToken,
            $tokenType ?? $this->tokenType,
            $refreshToken ?? $this->refreshToken,
            $expiresAt,
            $scopes ?? $this->scopes,
            $rawResponse ?? $this->rawResponse,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => $this->tokenType,
            'refresh_token' => $this->refreshToken,
            'expires_at' => $this->expiresAt,
            'scopes' => $this->scopes,
        ];
    }

    /**
     * @return list<string>
     */
    private static function normalizeScopes(mixed $scope): array
    {
        if (is_string($scope)) {
            $trimmed = trim($scope);

            if ($trimmed === '') {
                return [];
            }

            if (strpbrk($trimmed, " \t\n\r\f\v") === false) {
                return [$trimmed];
            }

            $parts = preg_split('/\s+/', $trimmed);

            if ($parts === false) {
                return [];
            }

            $result = [];

            foreach ($parts as $part) {
                if ($part !== '') {
                    $result[] = $part;
                }
            }

            return $result;
        }

        if (is_array($scope)) {
            $scopes = [];
            foreach ($scope as $item) {
                if (is_string($item) && $item !== '') {
                    $scopes[] = $item;
                }
            }

            return $scopes;
        }

        return [];
    }

    /**
     * @param array<mixed> $scopes
     */
    private static function validateScopes(array $scopes): void
    {
        foreach ($scopes as $scope) {
            if (!is_string($scope) || trim($scope) === '') {
                throw new InvalidArgumentException('Scopes must be non-empty strings');
            }
        }
    }
}
