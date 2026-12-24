<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\OAuth2\Client;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\OAuth2\Client\Internal\TokenPayloadCodec;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\OAuth2\Client\TokenStoreInterface;

final class DatabaseTokenStore extends AbstractDatabaseStore implements TokenStoreInterface
{
    private readonly TokenPayloadCodec $codec;

    /**
     * @param (Closure(): int)|null $clock
     * @param (callable(string, string): string)|null $encrypt
     * @param (callable(string, string): string)|null $decrypt
     */
    public function __construct(
        ConnectionInterface $connection,
        string $tablePrefix = '',
        ?Closure $clock = null,
        ?callable $encrypt = null,
        ?callable $decrypt = null,
        bool $allowPlaintext = false,
    ) {
        parent::__construct($connection, $tablePrefix, $clock);
        $this->codec = new TokenPayloadCodec($encrypt, $decrypt, $allowPlaintext);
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

            $token = is_string($payload) ? $this->codec->decode($payload, $key) : null;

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

        $payload = $this->codec->encode($token, $key);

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

                if (is_string($payload) && $this->codec->decode($payload, $tokenKey) !== null) {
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

}
