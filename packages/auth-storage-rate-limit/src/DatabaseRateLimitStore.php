<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\RateLimit;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Exception\DatabaseException;
use Renesans\Database\Exception\DeadlockException;
use Renesans\Database\Exception\UniqueConstraintViolationException;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitResult;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimitStoreException;
use Renesans\RateLimit\RateLimitStoreInterface;

final class DatabaseRateLimitStore extends AbstractDatabaseStore implements RateLimitStoreInterface
{
    private const int MAX_CAS_ATTEMPTS = 1000;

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

    public function attempt(RateLimitRule $rule, string $key, ?int $now = null): RateLimitResult
    {
        return $this->handle($rule, $key, $this->resolveNow($now), false);
    }

    public function peek(RateLimitRule $rule, string $key, ?int $now = null): RateLimitResult
    {
        return $this->handle($rule, $key, $this->resolveNow($now), true);
    }

    public function clear(string $key): void
    {
        $this->assertKey($key);
        $table = $this->table(TableNames::RATE_LIMIT_BUCKETS);
        $hashColumn = $this->column('storage_key_hash');

        try {
            $this->connection->transaction(function () use ($table, $hashColumn, $key): void {
                foreach (RateLimitAlgorithm::cases() as $algorithm) {
                    $this->connection->execute(
                        'DELETE FROM ' . $table . ' WHERE ' . $hashColumn . ' = ?',
                        [self::storageKeyHash($algorithm, $key)],
                    );
                }
            });
        } catch (DatabaseException $error) {
            throw new RateLimitStoreException('Failed to clear rate limit bucket', 0, $error);
        }
    }

    public function cleanup(?int $now = null): int
    {
        $current = $this->resolveNow($now);
        $table = $this->table(TableNames::RATE_LIMIT_BUCKETS);

        try {
            return $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$current],
            )->affectedRows();
        } catch (DatabaseException $error) {
            throw new RateLimitStoreException('Failed to clean up rate limit buckets', 0, $error);
        }
    }

    public function count(?int $now = null): int
    {
        $this->cleanup($now);

        return $this->run(
            fn (): int => $this->countRows(TableNames::RATE_LIMIT_BUCKETS),
            'Failed to count rate limit buckets',
            RateLimitStoreException::class,
        );
    }

    private function handle(RateLimitRule $rule, string $key, int $now, bool $peek): RateLimitResult
    {
        $this->assertKey($key);
        $storageHash = self::storageKeyHash($rule->algorithm, $key);

        try {
            if ($peek) {
                $row = $this->readRow($storageHash);
                $state = $row === null ? null : $this->decodeRow($row, $rule);

                return $this->compute($rule, $key, $now, $state, false)['result'];
            }

            for ($attempt = 0; $attempt < self::MAX_CAS_ATTEMPTS; $attempt++) {
                try {
                    $row = $this->readRow($storageHash);
                    $state = $row === null ? null : $this->decodeRow($row, $rule);

                    if ($state === null) {
                        $computed = $this->compute($rule, $key, $now, null, true);

                        if (!$computed['result']->isAllowed()) {
                            return $computed['result'];
                        }

                        try {
                            $this->insertState($storageHash, $rule, $computed['state']);

                            return $computed['result'];
                        } catch (UniqueConstraintViolationException) {
                            continue;
                        }
                    }

                    $computed = $this->compute($rule, $key, $now, $state, true);

                    if (!$computed['result']->isAllowed()) {
                        return $computed['result'];
                    }

                    $updated = $this->updateState(
                        $storageHash,
                        $rule,
                        $computed['state'],
                        $state['version'],
                    );

                    if ($updated === 1) {
                        return $computed['result'];
                    }
                } catch (DeadlockException) {
                    continue;
                }
            }

            throw new RateLimitStoreException('Unable to update rate limit bucket due to concurrent updates');
        } catch (DatabaseException $error) {
            throw new RateLimitStoreException('Failed to update rate limit bucket', 0, $error);
        }
    }

    /**
     * @param array{
     *     version: int,
     *     algorithm: string,
     *     window_start: int,
     *     used: int,
     *     tokens: float,
     *     last_refill: int,
     *     timestamps: list<int>,
     *     expires_at: int
     * }|null $state
     * @return array{
     *     result: RateLimitResult,
     *     state: array{
     *         algorithm: string,
     *         window_start: int,
     *         used: int,
     *         tokens: float,
     *         last_refill: int,
     *         timestamps: list<int>,
     *         expires_at: int
     *     }
     * }
     */
    private function compute(RateLimitRule $rule, string $key, int $now, ?array $state, bool $consume): array
    {
        return match ($rule->algorithm) {
            RateLimitAlgorithm::FixedWindow => $this->computeFixed($rule, $key, $now, $state, $consume),
            RateLimitAlgorithm::SlidingWindow => $this->computeSliding($rule, $key, $now, $state, $consume),
            RateLimitAlgorithm::TokenBucket => $this->computeTokenBucket($rule, $key, $now, $state, $consume),
        };
    }

    /**
     * @param array{
     *     version: int,
     *     algorithm: string,
     *     window_start: int,
     *     used: int,
     *     tokens: float,
     *     last_refill: int,
     *     timestamps: list<int>,
     *     expires_at: int
     * }|null $state
     * @return array{
     *     result: RateLimitResult,
     *     state: array{
     *         algorithm: string,
     *         window_start: int,
     *         used: int,
     *         tokens: float,
     *         last_refill: int,
     *         timestamps: list<int>,
     *         expires_at: int
     *     }
     * }
     */
    private function computeFixed(RateLimitRule $rule, string $key, int $now, ?array $state, bool $consume): array
    {
        $windowStart = intdiv($now, $rule->decaySeconds) * $rule->decaySeconds;
        $resetAt = $windowStart + $rule->decaySeconds;
        $used = $state !== null && $state['window_start'] === $windowStart ? $state['used'] : 0;
        $allowed = $used + $rule->cost <= $rule->maxAttempts;
        $resultUsed = $allowed && $consume ? $used + $rule->cost : $used;
        $retryAfter = $allowed ? 0 : max(1, $resetAt - $now);

        return [
            'result' => new RateLimitResult(
                $allowed,
                $rule->maxAttempts,
                max(0, $rule->maxAttempts - $resultUsed),
                $resetAt,
                $retryAfter,
                $resultUsed,
                $rule->algorithm,
                $key,
            ),
            'state' => [
                'algorithm' => $rule->algorithm->value,
                'window_start' => $windowStart,
                'used' => $resultUsed,
                'tokens' => 0.0,
                'last_refill' => 0,
                'timestamps' => [],
                'expires_at' => $resetAt,
            ],
        ];
    }

    /**
     * @param array{
     *     version: int,
     *     algorithm: string,
     *     window_start: int,
     *     used: int,
     *     tokens: float,
     *     last_refill: int,
     *     timestamps: list<int>,
     *     expires_at: int
     * }|null $state
     * @return array{
     *     result: RateLimitResult,
     *     state: array{
     *         algorithm: string,
     *         window_start: int,
     *         used: int,
     *         tokens: float,
     *         last_refill: int,
     *         timestamps: list<int>,
     *         expires_at: int
     *     }
     * }
     */
    private function computeSliding(RateLimitRule $rule, string $key, int $now, ?array $state, bool $consume): array
    {
        $cutoff = $now - $rule->decaySeconds;
        $active = [];

        if ($state !== null) {
            foreach ($state['timestamps'] as $timestamp) {
                if ($timestamp > $cutoff) {
                    $active[] = $timestamp;
                }
            }
        }

        $used = count($active);
        $allowed = $used + $rule->cost <= $rule->maxAttempts;
        $resultUsed = $used;

        if ($consume && $allowed) {
            $resultUsed = $used + $rule->cost;

            for ($index = 0; $index < $rule->cost; $index++) {
                $active[] = $now;
            }
        }

        sort($active);

        if ($consume && !$allowed && $used === 0) {
            $active = [];
        }

        $oldest = $active[0] ?? $now;
        $resetAt = $oldest + $rule->decaySeconds;
        $retryAfter = $allowed ? 0 : max(1, $resetAt - $now);
        $latest = $active === [] ? $now : $active[count($active) - 1];

        return [
            'result' => new RateLimitResult(
                $allowed,
                $rule->maxAttempts,
                max(0, $rule->maxAttempts - $resultUsed),
                $resetAt,
                $retryAfter,
                $resultUsed,
                $rule->algorithm,
                $key,
            ),
            'state' => [
                'algorithm' => $rule->algorithm->value,
                'window_start' => 0,
                'used' => $resultUsed,
                'tokens' => 0.0,
                'last_refill' => 0,
                'timestamps' => $active,
                'expires_at' => $latest + $rule->decaySeconds,
            ],
        ];
    }

    /**
     * @param array{
     *     version: int,
     *     algorithm: string,
     *     window_start: int,
     *     used: int,
     *     tokens: float,
     *     last_refill: int,
     *     timestamps: list<int>,
     *     expires_at: int
     * }|null $state
     * @return array{
     *     result: RateLimitResult,
     *     state: array{
     *         algorithm: string,
     *         window_start: int,
     *         used: int,
     *         tokens: float,
     *         last_refill: int,
     *         timestamps: list<int>,
     *         expires_at: int
     *     }
     * }
     */
    private function computeTokenBucket(RateLimitRule $rule, string $key, int $now, ?array $state, bool $consume): array
    {
        $tokens = $state === null ? (float) $rule->maxAttempts : $state['tokens'];
        $lastRefill = $state === null ? $now : $state['last_refill'];
        $elapsed = max(0, $now - $lastRefill);
        $tokens = min(
            (float) $rule->maxAttempts,
            $tokens + ($elapsed * $rule->maxAttempts / $rule->decaySeconds),
        );
        $allowed = $tokens + 1e-9 >= $rule->cost;

        if ($consume && $allowed) {
            $tokens = max(0.0, $tokens - $rule->cost);
        }

        $remaining = min($rule->maxAttempts, max(0, (int) floor($tokens + 1e-9)));
        $used = $rule->maxAttempts - $remaining;
        $resetAt = $now + (int) ceil(($rule->maxAttempts - $tokens) * $rule->decaySeconds / $rule->maxAttempts);
        $retryAfter = 0;

        if (!$allowed) {
            $retryAfter = max(1, (int) ceil(($rule->cost - $tokens) * $rule->decaySeconds / $rule->maxAttempts));
        }

        return [
            'result' => new RateLimitResult(
                $allowed,
                $rule->maxAttempts,
                $remaining,
                $resetAt,
                $retryAfter,
                $used,
                $rule->algorithm,
                $key,
            ),
            'state' => [
                'algorithm' => $rule->algorithm->value,
                'window_start' => 0,
                'used' => $used,
                'tokens' => $tokens,
                'last_refill' => $now,
                'timestamps' => [],
                'expires_at' => $resetAt,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readRow(string $storageHash): ?array
    {
        $sql = $this->cachedSql(
            'select_rate_limit_bucket',
            fn (): string => 'SELECT * FROM ' . $this->table(TableNames::RATE_LIMIT_BUCKETS)
                . ' WHERE ' . $this->column('storage_key_hash') . ' = ?',
        );

        return $this->connection->query($sql, [$storageHash])->first();
    }

    /**
     * @param array<string, mixed> $row
     * @return array{
     *     version: int,
     *     algorithm: string,
     *     window_start: int,
     *     used: int,
     *     tokens: float,
     *     last_refill: int,
     *     timestamps: list<int>,
     *     expires_at: int
     * }
     */
    private function decodeRow(array $row, RateLimitRule $rule): array
    {
        try {
            $algorithm = self::decodeString($row['algorithm'] ?? null, 'algorithm');

            if ($algorithm !== $rule->algorithm->value) {
                throw new InvalidArgumentException('Rate limit bucket algorithm does not match the rule.');
            }

            $version = self::decodeInt($row['version'] ?? null, 'version');

            if ($version < 1) {
                throw new InvalidArgumentException('Stored rate limit bucket version is invalid.');
            }

            $windowStart = self::decodeInt($row['window_start'] ?? null, 'window_start');
            $used = self::decodeInt($row['used'] ?? null, 'used');
            $lastRefill = self::decodeInt($row['last_refill'] ?? null, 'last_refill');
            $expiresAt = self::decodeInt($row['expires_at'] ?? null, 'expires_at');

            if ($windowStart < 0 || $used < 0 || $lastRefill < 0 || $expiresAt < 0) {
                throw new InvalidArgumentException('Stored rate limit bucket contains negative values.');
            }

            $tokens = self::decodeFloat($row['tokens'] ?? null, 'tokens');

            if ($tokens < 0.0 || !is_finite($tokens)) {
                throw new InvalidArgumentException('Stored rate limit bucket tokens are invalid.');
            }

            $decodedTimestamps = self::decodeJson($row['timestamps'] ?? null);

            if (!is_array($decodedTimestamps) || !array_is_list($decodedTimestamps)) {
                throw new InvalidArgumentException('Stored rate limit timestamps must be a list.');
            }

            $timestamps = [];

            foreach ($decodedTimestamps as $timestamp) {
                $value = self::decodeInt($timestamp, 'timestamps');

                if ($value < 0) {
                    throw new InvalidArgumentException('Stored rate limit timestamps must not be negative.');
                }

                $timestamps[] = $value;
            }
        } catch (InvalidArgumentException $error) {
            throw new RateLimitStoreException('Stored rate limit bucket is corrupted: ' . $error->getMessage(), 0, $error);
        }

        return [
            'version' => $version,
            'algorithm' => $algorithm,
            'window_start' => $windowStart,
            'used' => $used,
            'tokens' => $tokens,
            'last_refill' => $lastRefill,
            'timestamps' => $timestamps,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @param array{
     *     algorithm: string,
     *     window_start: int,
     *     used: int,
     *     tokens: float,
     *     last_refill: int,
     *     timestamps: list<int>,
     *     expires_at: int
     * } $state
     */
    private function insertState(string $storageHash, RateLimitRule $rule, array $state): void
    {
        $sql = $this->cachedSql(
            'insert_rate_limit_bucket',
            fn (): string => 'INSERT INTO ' . $this->table(TableNames::RATE_LIMIT_BUCKETS) . ' ('
                . $this->column('storage_key_hash') . ', '
                . $this->column('algorithm') . ', '
                . $this->column('window_start') . ', '
                . $this->column('used') . ', '
                . $this->column('tokens') . ', '
                . $this->column('last_refill') . ', '
                . $this->column('timestamps') . ', '
                . $this->column('version') . ', '
                . $this->column('expires_at')
                . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );

        $this->connection->execute($sql, [
            $storageHash,
            $rule->algorithm->value,
            $state['window_start'],
            $state['used'],
            $state['tokens'],
            $state['last_refill'],
            self::encodeJson($state['timestamps']),
            1,
            $state['expires_at'],
        ]);
    }

    /**
     * @param array{
     *     algorithm: string,
     *     window_start: int,
     *     used: int,
     *     tokens: float,
     *     last_refill: int,
     *     timestamps: list<int>,
     *     expires_at: int
     * } $state
     */
    private function updateState(string $storageHash, RateLimitRule $rule, array $state, int $version): int
    {
        $sql = $this->cachedSql(
            'update_rate_limit_bucket',
            fn (): string => 'UPDATE ' . $this->table(TableNames::RATE_LIMIT_BUCKETS) . ' SET '
                . $this->column('window_start') . ' = ?, '
                . $this->column('used') . ' = ?, '
                . $this->column('tokens') . ' = ?, '
                . $this->column('last_refill') . ' = ?, '
                . $this->column('timestamps') . ' = ?, '
                . $this->column('version') . ' = ?, '
                . $this->column('expires_at') . ' = ?'
                . ' WHERE ' . $this->column('storage_key_hash') . ' = ? AND '
                . $this->column('version') . ' = ?',
        );

        return $this->connection->execute($sql, [
            $state['window_start'],
            $state['used'],
            $state['tokens'],
            $state['last_refill'],
            self::encodeJson($state['timestamps']),
            $version + 1,
            $state['expires_at'],
            $storageHash,
            $version,
        ])->affectedRows();
    }

    private static function decodeFloat(mixed $value, string $field): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        throw new InvalidArgumentException(sprintf('Stored auth storage field "%s" must be a number.', $field));
    }

    private static function storageKeyHash(RateLimitAlgorithm $algorithm, string $key): string
    {
        return hash('sha256', $algorithm->value . "\0" . $key);
    }

    private function resolveNow(?int $now): int
    {
        if ($now !== null) {
            if ($now < 0) {
                throw new InvalidRateLimitException('Rate limit timestamp must not be negative');
            }

            return $now;
        }

        $value = $this->now();

        if ($value < 0) {
            throw new InvalidRateLimitException('Rate limit timestamp must not be negative');
        }

        return $value;
    }

    private function assertKey(string $key): void
    {
        if (trim($key) === '') {
            throw new InvalidRateLimitException('Rate limit key must not be empty');
        }
    }
}
