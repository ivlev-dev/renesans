<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Oidc;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\Oidc\Client\OidcAuthorizationState;
use Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface;
use Renesans\Oidc\Exception\OidcException;

final class DatabaseOidcAuthorizationStateStore extends AbstractDatabaseStore implements OidcAuthorizationStateStoreInterface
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

    public function save(OidcAuthorizationState $state): void
    {
        $now = $this->now();
        $stateHash = self::hashState($state->state);

        if ($state->expiresAt - $now <= 0) {
            $this->run(
                fn (): int => $this->deleteRow(TableNames::OIDC_CLIENT_STATES, 'state_hash', $stateHash),
                'Failed to delete expired OIDC authorization state',
                OidcException::class,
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
                'max_age' => $state->maxAge,
            ]);
        } catch (InvalidArgumentException $error) {
            throw new OidcException('Unable to encode OIDC authorization state', 0, $error);
        }

        $this->run(
            fn (): int => $this->upsert(
                TableNames::OIDC_CLIENT_STATES,
                ['state_hash', 'payload', 'expires_at'],
                [$stateHash, $payload, $state->expiresAt],
            ),
            'Failed to save OIDC authorization state',
            OidcException::class,
        );
    }

    public function consume(string $state, ?int $now = null): ?OidcAuthorizationState
    {
        $stateHash = self::hashState($state);
        $table = $this->table(TableNames::OIDC_CLIENT_STATES);
        $hashColumn = $this->column('state_hash');
        $payloadColumn = $this->column('payload');

        return $this->run(function () use ($table, $hashColumn, $payloadColumn, $stateHash, $now): ?OidcAuthorizationState {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $hashColumn . ' = ?',
                [$stateHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $rawPayload = $row['payload'] ?? null;

            if (!is_string($rawPayload)) {
                $this->deleteRow(TableNames::OIDC_CLIENT_STATES, 'state_hash', $stateHash);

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

            if ($stored->isExpired($now ?? $this->now())) {
                return null;
            }

            return $stored;
        }, 'Failed to consume OIDC authorization state', OidcException::class);
    }

    public function cleanup(?int $now = null): int
    {
        $current = $now ?? $this->now();
        $table = $this->table(TableNames::OIDC_CLIENT_STATES);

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

            return $deleted + $this->deleteByKeys(TableNames::OIDC_CLIENT_STATES, 'state_hash', $corrupt);
        }, 'Failed to clean up OIDC authorization states', OidcException::class);
    }

    public function count(?int $now = null): int
    {
        $this->cleanup($now);

        return $this->run(
            fn (): int => $this->countRows(TableNames::OIDC_CLIENT_STATES),
            'Failed to count OIDC authorization states',
            OidcException::class,
        );
    }

    private static function hashState(string $state): string
    {
        return hash('sha256', $state);
    }

    private static function decode(string $payload): ?OidcAuthorizationState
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
        $maxAge = $decoded['max_age'] ?? null;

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

        if ($maxAge !== null && !is_int($maxAge)) {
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
            return new OidcAuthorizationState(
                $state,
                $codeVerifier,
                $redirectUri,
                $scopes,
                $nonce,
                $createdAt,
                $expiresAt,
                $maxAge,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
