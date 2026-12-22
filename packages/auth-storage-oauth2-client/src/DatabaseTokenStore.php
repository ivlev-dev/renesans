<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\OAuth2\Client;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\OAuth2\Client\TokenStoreInterface;

final class DatabaseTokenStore extends AbstractDatabaseStore implements TokenStoreInterface
{
    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        ConnectionInterface $connection,
        string $tablePrefix = '',
        ?Closure $clock = null,
    ) {
        parent::__construct($connection, $tablePrefix, $clock);
    }

    public function get(string $key = 'default'): ?OAuth2Token
    {
        $table = $this->table(TableNames::OAUTH2_CLIENT_TOKENS);
        $keyColumn = $this->column('token_key');

        return $this->run(function () use ($table, $keyColumn, $key): ?OAuth2Token {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $keyColumn . ' = ?',
                [$key],
            )->first();

            if ($row === null) {
                return null;
            }

            try {
                $expiresAt = self::decodeNullableInt($row['expires_at'] ?? null, 'expires_at');
            } catch (InvalidArgumentException) {
                $this->deleteRow(TableNames::OAUTH2_CLIENT_TOKENS, 'token_key', $key);

                return null;
            }

            if ($expiresAt !== null && $expiresAt <= $this->now()) {
                $this->deleteRow(TableNames::OAUTH2_CLIENT_TOKENS, 'token_key', $key);

                return null;
            }

            $payload = $row['payload'] ?? null;

            $token = is_string($payload) ? self::decode($payload) : null;

            if ($token === null) {
                $this->deleteRow(TableNames::OAUTH2_CLIENT_TOKENS, 'token_key', $key);

                return null;
            }

            return $token;
        }, 'Failed to read OAuth2 token', OAuth2ClientException::class);
    }

    public function save(OAuth2Token $token, string $key = 'default'): void
    {
        $this->validateKey($key);
        $now = $this->now();
        $expiresAt = null;

        if (!$token->hasRefreshToken() && $token->expiresAt !== null) {
            $expiresAt = $token->expiresAt;

            if ($expiresAt - $now <= 0) {
                $this->clear($key);

                return;
            }
        }

        try {
            $payload = self::encodeJson([
                'access_token' => $token->accessToken,
                'token_type' => $token->tokenType,
                'refresh_token' => $token->refreshToken,
                'expires_at' => $token->expiresAt,
                'scopes' => $token->scopes,
                'raw_response' => $token->rawResponse,
            ]);
        } catch (InvalidArgumentException $error) {
            throw new OAuth2ClientException('Unable to encode OAuth2 token', 0, $error);
        }

        $this->run(
            fn (): int => $this->upsert(
                TableNames::OAUTH2_CLIENT_TOKENS,
                ['token_key', 'payload', 'expires_at', 'updated_at'],
                [$key, $payload, $expiresAt, $now],
            ),
            'Failed to save OAuth2 token',
            OAuth2ClientException::class,
        );
    }

    public function clear(string $key = 'default'): void
    {
        $this->run(
            fn (): int => $this->deleteRow(TableNames::OAUTH2_CLIENT_TOKENS, 'token_key', $key),
            'Failed to clear OAuth2 token',
            OAuth2ClientException::class,
        );
    }

    public function has(string $key = 'default'): bool
    {
        $table = $this->table(TableNames::OAUTH2_CLIENT_TOKENS);
        $keyColumn = $this->column('token_key');

        return $this->run(function () use ($table, $keyColumn, $key): bool {
            $row = $this->connection->query(
                'SELECT ' . $this->column('expires_at') . ' FROM ' . $table
                . ' WHERE ' . $keyColumn . ' = ?',
                [$key],
            )->first();

            if ($row === null) {
                return false;
            }

            try {
                $expiresAt = self::decodeNullableInt($row['expires_at'] ?? null, 'expires_at');
            } catch (InvalidArgumentException) {
                $this->deleteRow(TableNames::OAUTH2_CLIENT_TOKENS, 'token_key', $key);

                return false;
            }

            if ($expiresAt !== null && $expiresAt <= $this->now()) {
                $this->deleteRow(TableNames::OAUTH2_CLIENT_TOKENS, 'token_key', $key);

                return false;
            }

            return true;
        }, 'Failed to check OAuth2 token', OAuth2ClientException::class);
    }

    public function cleanup(?int $now = null): int
    {
        $current = $now ?? $this->now();
        $table = $this->table(TableNames::OAUTH2_CLIENT_TOKENS);

        return $this->run(function () use ($table, $current): int {
            $deleted = $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' IS NOT NULL'
                . ' AND ' . $this->column('expires_at') . ' <= ?',
                [$current],
            )->affectedRows();
            $rows = $this->connection->query('SELECT * FROM ' . $table)->rows();
            $corrupt = [];

            foreach ($rows as $row) {
                $tokenKey = $row['token_key'] ?? null;

                if (!is_string($tokenKey)) {
                    continue;
                }

                $payload = $row['payload'] ?? null;

                if (is_string($payload) && self::decode($payload) !== null) {
                    try {
                        self::decodeNullableInt($row['expires_at'] ?? null, 'expires_at');
                        continue;
                    } catch (InvalidArgumentException) {
                        // Malformed expires_at makes the stored token unusable; skip it.
                    }
                }

                $corrupt[] = $tokenKey;
            }

            return $deleted + $this->deleteByKeys(TableNames::OAUTH2_CLIENT_TOKENS, 'token_key', $corrupt);
        }, 'Failed to clean up OAuth2 tokens', OAuth2ClientException::class);
    }

    public function count(): int
    {
        return $this->run(
            fn (): int => $this->countRows(TableNames::OAUTH2_CLIENT_TOKENS),
            'Failed to count OAuth2 tokens',
            OAuth2ClientException::class,
        );
    }

    private function validateKey(string $key): void
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Token store key must not be empty');
        }
    }

    private static function decode(string $payload): ?OAuth2Token
    {
        try {
            $decoded = self::decodeJson($payload);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $accessToken = $decoded['access_token'] ?? null;
        $tokenType = $decoded['token_type'] ?? null;
        $refreshToken = $decoded['refresh_token'] ?? null;
        $expiresAt = $decoded['expires_at'] ?? null;
        $scopes = $decoded['scopes'] ?? null;
        $rawResponse = $decoded['raw_response'] ?? null;

        if (!is_string($accessToken) || trim($accessToken) === '') {
            return null;
        }

        if (!is_string($tokenType) || $tokenType === '') {
            return null;
        }

        if ($refreshToken !== null && !is_string($refreshToken)) {
            return null;
        }

        if ($expiresAt !== null && !is_int($expiresAt)) {
            return null;
        }

        if (!is_array($scopes) || !array_is_list($scopes)) {
            return null;
        }

        foreach ($scopes as $scope) {
            if (!is_string($scope)) {
                return null;
            }
        }

        if ($rawResponse !== null) {
            if (!is_array($rawResponse) || (array_is_list($rawResponse) && $rawResponse !== [])) {
                return null;
            }

            foreach ($rawResponse as $name => $_) {
                if (!is_string($name)) {
                    return null;
                }
            }
        }

        /** @var list<string> $scopes */
        /** @var array<string, mixed>|null $rawResponse */
        try {
            return new OAuth2Token(
                $accessToken,
                $tokenType,
                $refreshToken,
                $expiresAt,
                $scopes,
                $rawResponse,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
