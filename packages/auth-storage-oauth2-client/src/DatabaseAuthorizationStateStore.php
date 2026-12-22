<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\OAuth2\Client;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\OAuth2\Client\AuthorizationState;
use Renesans\OAuth2\Client\AuthorizationStateStoreInterface;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;

final class DatabaseAuthorizationStateStore extends AbstractDatabaseStore implements AuthorizationStateStoreInterface
{
    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        ConnectionInterface $connection,
        string $tablePrefix = '',
        ?Closure $clock = null,
        private readonly int $ttl = 600,
    ) {
        if ($this->ttl <= 0) {
            throw new InvalidArgumentException('State TTL must be positive');
        }

        parent::__construct($connection, $tablePrefix, $clock);
    }

    public function save(AuthorizationState $state): void
    {
        $now = $this->now();
        $expiresAt = min($state->expiresAt, $state->createdAt + $this->ttl);
        $stateHash = self::hashState($state->state);

        if ($expiresAt - $now <= 0) {
            $this->run(
                fn (): int => $this->deleteRow(TableNames::OAUTH2_CLIENT_STATES, 'state_hash', $stateHash),
                'Failed to delete expired OAuth2 authorization state',
                OAuth2ClientException::class,
            );

            return;
        }

        try {
            $payload = self::encodeJson([
                'state' => $state->state,
                'code_verifier' => $state->codeVerifier,
                'redirect_uri' => $state->redirectUri,
                'scopes' => $state->scopes,
                'nonce' => $state->nonce,
                'created_at' => $state->createdAt,
                'expires_at' => $state->expiresAt,
            ]);
        } catch (InvalidArgumentException $error) {
            throw new OAuth2ClientException('Unable to encode OAuth2 authorization state', 0, $error);
        }

        $this->run(
            fn (): int => $this->upsert(
                TableNames::OAUTH2_CLIENT_STATES,
                ['state_hash', 'payload', 'created_at', 'expires_at'],
                [$stateHash, $payload, $state->createdAt, $expiresAt],
            ),
            'Failed to save OAuth2 authorization state',
            OAuth2ClientException::class,
        );
    }

    public function consume(string $state, ?int $now = null): ?AuthorizationState
    {
        $stateHash = self::hashState($state);
        $table = $this->table(TableNames::OAUTH2_CLIENT_STATES);
        $hashColumn = $this->column('state_hash');
        $payloadColumn = $this->column('payload');

        return $this->run(function () use ($table, $hashColumn, $payloadColumn, $stateHash, $now): ?AuthorizationState {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $hashColumn . ' = ?',
                [$stateHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $rawPayload = $row['payload'] ?? null;

            if (!is_string($rawPayload)) {
                $this->deleteRow(TableNames::OAUTH2_CLIENT_STATES, 'state_hash', $stateHash);

                return null;
            }

            $deleted = $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $hashColumn . ' = ? AND ' . $payloadColumn . ' = ?',
                [$stateHash, $rawPayload],
            );

            if ($deleted->affectedRows() !== 1) {
                return null;
            }

            $stored = self::decode($rawPayload);

            if ($stored === null || self::hashState($stored->state) !== $stateHash) {
                return null;
            }

            $current = $now ?? $this->now();

            if ($stored->isExpired($current) || $current >= $stored->createdAt + $this->ttl) {
                return null;
            }

            return $stored;
        }, 'Failed to consume OAuth2 authorization state', OAuth2ClientException::class);
    }

    public function cleanup(?int $now = null): int
    {
        $current = $now ?? $this->now();
        $table = $this->table(TableNames::OAUTH2_CLIENT_STATES);

        return $this->run(function () use ($table, $current): int {
            $deleted = $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$current],
            )->affectedRows();
            $rows = $this->connection->query('SELECT * FROM ' . $table)->rows();
            $corrupt = [];

            foreach ($rows as $row) {
                $payload = $row['payload'] ?? null;
                $stateHash = $row['state_hash'] ?? null;

                if (!is_string($stateHash)) {
                    continue;
                }

                if (is_string($payload) && self::decode($payload) !== null) {
                    continue;
                }

                $corrupt[] = $stateHash;
            }

            return $deleted + $this->deleteByKeys(TableNames::OAUTH2_CLIENT_STATES, 'state_hash', $corrupt);
        }, 'Failed to clean up OAuth2 authorization states', OAuth2ClientException::class);
    }

    public function count(?int $now = null): int
    {
        $this->cleanup($now);

        return $this->run(
            fn (): int => $this->countRows(TableNames::OAUTH2_CLIENT_STATES),
            'Failed to count OAuth2 authorization states',
            OAuth2ClientException::class,
        );
    }

    private static function hashState(string $state): string
    {
        return hash('sha256', $state);
    }

    private static function decode(string $payload): ?AuthorizationState
    {
        try {
            $decoded = self::decodeJson($payload);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $state = $decoded['state'] ?? null;
        $codeVerifier = $decoded['code_verifier'] ?? null;
        $redirectUri = $decoded['redirect_uri'] ?? null;
        $scopes = $decoded['scopes'] ?? null;
        $nonce = $decoded['nonce'] ?? null;
        $createdAt = $decoded['created_at'] ?? null;
        $expiresAt = $decoded['expires_at'] ?? null;

        if (!is_string($state) || trim($state) === '') {
            return null;
        }

        if ($codeVerifier !== null && !is_string($codeVerifier)) {
            return null;
        }

        if ($redirectUri !== null && !is_string($redirectUri)) {
            return null;
        }

        if ($nonce !== null && !is_string($nonce)) {
            return null;
        }

        if (!is_int($createdAt) || !is_int($expiresAt)) {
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

        /** @var list<string> $scopes */
        try {
            return new AuthorizationState(
                $state,
                $codeVerifier,
                $redirectUri,
                $scopes,
                $nonce,
                $createdAt,
                $expiresAt,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
