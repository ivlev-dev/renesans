<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Oidc;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\Oidc\Client\DiscoveryCacheInterface;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Exception\DiscoveryException;
use Throwable;

final class DatabaseDiscoveryCache extends AbstractDatabaseStore implements DiscoveryCacheInterface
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
            throw new InvalidArgumentException('Discovery cache TTL must be positive');
        }

        parent::__construct($connection, $tablePrefix, $clock);
    }

    public function get(string $issuer, ?int $now = null): ?ProviderMetadata
    {
        $normalized = rtrim($issuer, '/');
        $issuerHash = self::hashIssuer($normalized);
        $table = $this->table(TableNames::OIDC_DISCOVERY_CACHE);
        $hashColumn = $this->column('issuer_hash');

        return $this->run(function () use ($table, $hashColumn, $issuerHash, $now): ?ProviderMetadata {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $hashColumn . ' = ?',
                [$issuerHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $current = $now ?? $this->now();

            try {
                $expiresAt = self::decodeInt($row['expires_at'] ?? null, 'expires_at');
            } catch (InvalidArgumentException) {
                $this->deleteRow(TableNames::OIDC_DISCOVERY_CACHE, 'issuer_hash', $issuerHash);

                return null;
            }

            if ($expiresAt <= $current) {
                $this->deleteRow(TableNames::OIDC_DISCOVERY_CACHE, 'issuer_hash', $issuerHash);

                return null;
            }

            $payload = $row['payload'] ?? null;

            if (!is_string($payload)) {
                $this->deleteRow(TableNames::OIDC_DISCOVERY_CACHE, 'issuer_hash', $issuerHash);

                return null;
            }

            $entry = self::decodeEntry($payload);

            if ($entry === null) {
                $this->deleteRow(TableNames::OIDC_DISCOVERY_CACHE, 'issuer_hash', $issuerHash);

                return null;
            }

            try {
                return ProviderMetadata::fromArray($entry['metadata'], $entry['issuer']);
            } catch (Throwable) {
                $this->deleteRow(TableNames::OIDC_DISCOVERY_CACHE, 'issuer_hash', $issuerHash);

                return null;
            }
        }, 'Failed to read OIDC discovery cache entry', DiscoveryException::class);
    }

    public function set(string $issuer, ProviderMetadata $metadata, ?int $expiresAt = null): void
    {
        $normalized = rtrim($issuer, '/');
        $issuerHash = self::hashIssuer($normalized);
        $now = $this->now();
        $expiry = $expiresAt ?? $now + $this->ttlSeconds;

        if ($expiry - $now <= 0) {
            $this->delete($issuer);

            return;
        }

        try {
            $payload = self::encodeJson([
                'issuer' => $metadata->issuer,
                'metadata' => $metadata->toArray(),
            ]);
        } catch (InvalidArgumentException $error) {
            throw new DiscoveryException('Unable to encode OIDC discovery metadata', 0, $error);
        }

        $this->run(
            fn (): int => $this->upsert(
                TableNames::OIDC_DISCOVERY_CACHE,
                ['issuer_hash', 'issuer', 'payload', 'expires_at'],
                [$issuerHash, $normalized, $payload, $expiry],
            ),
            'Failed to save OIDC discovery cache entry',
            DiscoveryException::class,
        );
    }

    public function delete(string $issuer): void
    {
        $issuerHash = self::hashIssuer(rtrim($issuer, '/'));

        $this->run(
            fn (): int => $this->deleteRow(TableNames::OIDC_DISCOVERY_CACHE, 'issuer_hash', $issuerHash),
            'Failed to delete OIDC discovery cache entry',
            DiscoveryException::class,
        );
    }

    public function clear(): void
    {
        $table = $this->table(TableNames::OIDC_DISCOVERY_CACHE);

        $this->run(
            fn (): int => $this->connection->execute('DELETE FROM ' . $table)->affectedRows(),
            'Failed to clear OIDC discovery cache',
            DiscoveryException::class,
        );
    }

    public function cleanup(?int $now = null): int
    {
        $current = $now ?? $this->now();
        $table = $this->table(TableNames::OIDC_DISCOVERY_CACHE);

        return $this->run(function () use ($table, $current): int {
            $deleted = $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$current],
            )->affectedRows();
            $rows = $this->connection->query('SELECT * FROM ' . $table)->rows();
            $corrupt = [];

            foreach ($rows as $row) {
                $issuerHash = $row['issuer_hash'] ?? null;

                if (!is_string($issuerHash)) {
                    continue;
                }

                $payload = $row['payload'] ?? null;

                if (is_string($payload) && self::decodeEntry($payload) !== null) {
                    continue;
                }

                $corrupt[] = $issuerHash;
            }

            return $deleted + $this->deleteByKeys(TableNames::OIDC_DISCOVERY_CACHE, 'issuer_hash', $corrupt);
        }, 'Failed to clean up OIDC discovery cache', DiscoveryException::class);
    }

    public function count(?int $now = null): int
    {
        $this->cleanup($now);

        return $this->run(
            fn (): int => $this->countRows(TableNames::OIDC_DISCOVERY_CACHE),
            'Failed to count OIDC discovery cache entries',
            DiscoveryException::class,
        );
    }

    private static function hashIssuer(string $issuer): string
    {
        return hash('sha256', $issuer);
    }

    /**
     * @return array{issuer: string, metadata: array<string, mixed>}|null
     */
    private static function decodeEntry(string $payload): ?array
    {
        try {
            $decoded = self::decodeJson($payload);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $issuer = $decoded['issuer'] ?? null;
        $metadata = $decoded['metadata'] ?? null;

        if (!is_string($issuer) || trim($issuer) === '') {
            return null;
        }

        if (!is_array($metadata) || (array_is_list($metadata) && $metadata !== [])) {
            return null;
        }

        foreach ($metadata as $name => $_) {
            if (!is_string($name)) {
                return null;
            }
        }

        /** @var array<string, mixed> $metadata */
        return [
            'issuer' => $issuer,
            'metadata' => $metadata,
        ];
    }
}
