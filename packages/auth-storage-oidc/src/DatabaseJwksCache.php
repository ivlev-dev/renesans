<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Oidc;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\Jwt\Key\JwkSet;
use Renesans\Jwt\Key\KeySet;
use Renesans\Oidc\Client\JwksCacheInterface;
use Renesans\Oidc\Exception\JwksException;
use Renesans\Oidc\Exception\OidcException;
use Renesans\Oidc\Provider\JwkExporter;
use Throwable;

final class DatabaseJwksCache extends AbstractDatabaseStore implements JwksCacheInterface
{
    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        ConnectionInterface $connection,
        string $tablePrefix = '',
        ?Closure $clock = null,
        private readonly int $ttlSeconds = 3600,
    ) {
        if ($this->ttlSeconds < 1) {
            throw new InvalidArgumentException('JWKS cache TTL must be positive');
        }

        parent::__construct($connection, $tablePrefix, $clock);
    }

    public function get(string $jwksUri, ?int $now = null): ?KeySet
    {
        $jwksUriHash = self::hashUri($jwksUri);
        $table = $this->table(TableNames::OIDC_JWKS_CACHE);
        $hashColumn = $this->column('jwks_uri_hash');

        return $this->run(function () use ($table, $hashColumn, $jwksUriHash, $now): ?KeySet {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $hashColumn . ' = ?',
                [$jwksUriHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $current = $now ?? $this->now();

            try {
                $expiresAt = self::decodeInt($row['expires_at'] ?? null, 'expires_at');
            } catch (InvalidArgumentException) {
                $this->deleteRow(TableNames::OIDC_JWKS_CACHE, 'jwks_uri_hash', $jwksUriHash);

                return null;
            }

            if ($expiresAt <= $current) {
                $this->deleteRow(TableNames::OIDC_JWKS_CACHE, 'jwks_uri_hash', $jwksUriHash);

                return null;
            }

            $payload = $row['payload'] ?? null;

            if (!is_string($payload)) {
                $this->deleteRow(TableNames::OIDC_JWKS_CACHE, 'jwks_uri_hash', $jwksUriHash);

                return null;
            }

            $keys = self::decodeKeys($payload);

            if ($keys === null) {
                $this->deleteRow(TableNames::OIDC_JWKS_CACHE, 'jwks_uri_hash', $jwksUriHash);

                return null;
            }

            try {
                return JwkSet::fromArray(['keys' => $keys])->toKeySet();
            } catch (Throwable) {
                $this->deleteRow(TableNames::OIDC_JWKS_CACHE, 'jwks_uri_hash', $jwksUriHash);

                return null;
            }
        }, 'Failed to read OIDC JWKS cache entry', JwksException::class);
    }

    public function set(string $jwksUri, KeySet $keys, ?int $expiresAt = null): void
    {
        $jwksUriHash = self::hashUri($jwksUri);
        $now = $this->now();
        $expiry = $expiresAt ?? $now + $this->ttlSeconds;

        if ($expiry - $now <= 0) {
            $this->delete($jwksUri);

            return;
        }

        try {
            $payload = self::encodeJson(JwkExporter::exportKeys($keys));
        } catch (OidcException $error) {
            throw new JwksException('Unable to export JWKS keys', 0, $error);
        } catch (InvalidArgumentException $error) {
            throw new JwksException('Unable to encode JWKS keys', 0, $error);
        }

        $this->run(
            fn (): int => $this->upsert(
                TableNames::OIDC_JWKS_CACHE,
                ['jwks_uri_hash', 'jwks_uri', 'payload', 'expires_at'],
                [$jwksUriHash, $jwksUri, $payload, $expiry],
            ),
            'Failed to save OIDC JWKS cache entry',
            JwksException::class,
        );
    }

    public function delete(string $jwksUri): void
    {
        $jwksUriHash = self::hashUri($jwksUri);

        $this->run(
            fn (): int => $this->deleteRow(TableNames::OIDC_JWKS_CACHE, 'jwks_uri_hash', $jwksUriHash),
            'Failed to delete OIDC JWKS cache entry',
            JwksException::class,
        );
    }

    public function clear(): void
    {
        $table = $this->table(TableNames::OIDC_JWKS_CACHE);

        $this->run(
            fn (): int => $this->connection->execute('DELETE FROM ' . $table)->affectedRows(),
            'Failed to clear OIDC JWKS cache',
            JwksException::class,
        );
    }

    public function cleanup(?int $now = null): int
    {
        $current = $now ?? $this->now();
        $table = $this->table(TableNames::OIDC_JWKS_CACHE);

        return $this->run(function () use ($table, $current): int {
            $deleted = $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$current],
            )->affectedRows();
            $rows = $this->connection->query('SELECT * FROM ' . $table)->rows();
            $corrupt = [];

            foreach ($rows as $row) {
                $jwksUriHash = $row['jwks_uri_hash'] ?? null;

                if (!is_string($jwksUriHash)) {
                    continue;
                }

                $payload = $row['payload'] ?? null;

                if (is_string($payload) && self::decodeKeys($payload) !== null) {
                    continue;
                }

                $corrupt[] = $jwksUriHash;
            }

            return $deleted + $this->deleteByKeys(TableNames::OIDC_JWKS_CACHE, 'jwks_uri_hash', $corrupt);
        }, 'Failed to clean up OIDC JWKS cache', JwksException::class);
    }

    public function count(?int $now = null): int
    {
        $this->cleanup($now);

        return $this->run(
            fn (): int => $this->countRows(TableNames::OIDC_JWKS_CACHE),
            'Failed to count OIDC JWKS cache entries',
            JwksException::class,
        );
    }

    private static function hashUri(string $jwksUri): string
    {
        return hash('sha256', $jwksUri);
    }

    /**
     * @return list<array<array-key, mixed>>|null
     */
    private static function decodeKeys(string $payload): ?array
    {
        try {
            $decoded = self::decodeJson($payload);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $rawKeys = $decoded['keys'] ?? null;

        if (!is_array($rawKeys) || $rawKeys === [] || !array_is_list($rawKeys)) {
            return null;
        }

        $keys = [];

        foreach ($rawKeys as $rawKey) {
            if (!is_array($rawKey) || (array_is_list($rawKey) && $rawKey !== [])) {
                return null;
            }

            foreach ($rawKey as $name => $_) {
                if (!is_string($name)) {
                    return null;
                }
            }

            $keys[] = $rawKey;
        }

        return $keys;
    }
}
