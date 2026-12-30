<?php

declare(strict_types=1);

namespace Renesans\Redis;

use Closure;
use Renesans\EventLoop\EventLoop;

final class RedisClient
{
    private readonly RedisPool $pool;

    /**
     * @var (Closure(string, Closure(): mixed): mixed)|null
     */
    private ?Closure $commandWrapper = null;

    public function __construct(
        RedisOptions|RedisPool $target,
        ?RedisPoolOptions $poolOptions = null,
        ?EventLoop $loop = null,
    ) {
        $this->pool = $target instanceof RedisPool
            ? $target
            : new RedisPool($target, $poolOptions, $loop);
    }

    /**
     * @param (callable(string, callable(): mixed): mixed)|null $wrapper
     */
    public function setCommandWrapper(?callable $wrapper): self
    {
        $this->commandWrapper = $wrapper === null ? null : Closure::fromCallable($wrapper);

        return $this;
    }

    public function command(string $name, mixed ...$args): mixed
    {
        return $this->execute(
            $name,
            fn (): mixed => $this->pool->withConnection(
                static fn (RedisConnection $connection): mixed => $connection->command($name, ...$args),
            ),
        );
    }

    public function ping(): bool
    {
        $result = $this->command('PING');

        return $result === 'PONG' || $result === true;
    }

    public function get(string $key): ?string
    {
        $result = $this->command('GET', $key);

        if ($result === null) {
            return null;
        }

        return is_string($result) ? $result : (string) $result;
    }

    public function set(string $key, mixed $value, ?int $ttlSeconds = null): bool
    {
        $args = [$key, $value];

        if ($ttlSeconds !== null) {
            if ($ttlSeconds <= 0) {
                throw new \InvalidArgumentException('TTL must be a positive number of seconds');
            }

            $args[] = 'EX';
            $args[] = $ttlSeconds;
        }

        $result = $this->command('SET', ...$args);

        return $result === 'OK' || $result === true;
    }

    public function setex(string $key, int $ttlSeconds, mixed $value): bool
    {
        if ($ttlSeconds <= 0) {
            throw new \InvalidArgumentException('TTL must be a positive number of seconds');
        }

        $result = $this->command('SETEX', $key, $ttlSeconds, $value);

        return $result === 'OK' || $result === true;
    }

    public function del(string ...$keys): int
    {
        if ($keys === []) {
            return 0;
        }

        return (int) $this->command('DEL', ...$keys);
    }

    public function exists(string ...$keys): int
    {
        if ($keys === []) {
            return 0;
        }

        return (int) $this->command('EXISTS', ...$keys);
    }

    public function expire(string $key, int $seconds): bool
    {
        return (int) $this->command('EXPIRE', $key, $seconds) === 1;
    }

    public function ttl(string $key): int
    {
        return (int) $this->command('TTL', $key);
    }

    public function incr(string $key, int $by = 1): int
    {
        if ($by === 1) {
            return (int) $this->command('INCR', $key);
        }

        return (int) $this->command('INCRBY', $key, $by);
    }

    public function decr(string $key, int $by = 1): int
    {
        if ($by === 1) {
            return (int) $this->command('DECR', $key);
        }

        return (int) $this->command('DECRBY', $key, $by);
    }

    public function hget(string $key, string $field): ?string
    {
        $result = $this->command('HGET', $key, $field);

        if ($result === null) {
            return null;
        }

        return is_string($result) ? $result : (string) $result;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function hset(string $key, array $fields): int
    {
        if ($fields === []) {
            throw new \InvalidArgumentException('HSET requires at least one field');
        }

        $args = [$key];

        foreach ($fields as $field => $value) {
            $args[] = (string) $field;
            $args[] = $value;
        }

        return (int) $this->command('HSET', ...$args);
    }

    /**
     * @return list<?string>
     */
    public function hmget(string $key, string ...$fields): array
    {
        if ($fields === []) {
            return [];
        }

        $result = $this->command('HMGET', $key, ...$fields);

        if (!is_array($result)) {
            return [];
        }

        $values = [];

        foreach ($result as $value) {
            $values[] = $value === null ? null : (is_string($value) ? $value : (string) $value);
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    public function hgetall(string $key): array
    {
        $result = $this->command('HGETALL', $key);

        if (!is_array($result) || $result === []) {
            return [];
        }

        if (!array_is_list($result)) {
            $normalized = [];

            foreach ($result as $field => $value) {
                $normalized[(string) $field] = is_string($value) ? $value : (string) $value;
            }

            return $normalized;
        }

        $normalized = [];
        $count = count($result);

        for ($index = 0; $index + 1 < $count; $index += 2) {
            $field = $result[$index];
            $value = $result[$index + 1];
            $normalized[is_string($field) ? $field : (string) $field] = is_string($value) ? $value : (string) $value;
        }

        return $normalized;
    }

    public function hdel(string $key, string ...$fields): int
    {
        if ($fields === []) {
            return 0;
        }

        return (int) $this->command('HDEL', $key, ...$fields);
    }

    public function lpush(string $key, mixed ...$values): int
    {
        if ($values === []) {
            throw new \InvalidArgumentException('LPUSH requires at least one value');
        }

        return (int) $this->command('LPUSH', $key, ...$values);
    }

    public function rpush(string $key, mixed ...$values): int
    {
        if ($values === []) {
            throw new \InvalidArgumentException('RPUSH requires at least one value');
        }

        return (int) $this->command('RPUSH', $key, ...$values);
    }

    public function lpop(string $key, ?int $count = null): mixed
    {
        if ($count === null) {
            return $this->normalizeNullableString($this->command('LPOP', $key));
        }

        if ($count < 0) {
            throw new \InvalidArgumentException('LPOP count must not be negative');
        }

        return $this->normalizeNullableList($this->command('LPOP', $key, $count));
    }

    public function rpop(string $key, ?int $count = null): mixed
    {
        if ($count === null) {
            return $this->normalizeNullableString($this->command('RPOP', $key));
        }

        if ($count < 0) {
            throw new \InvalidArgumentException('RPOP count must not be negative');
        }

        return $this->normalizeNullableList($this->command('RPOP', $key, $count));
    }

    /**
     * @return list<string>
     */
    public function lrange(string $key, int $start, int $stop): array
    {
        $result = $this->command('LRANGE', $key, $start, $stop);

        if (!is_array($result)) {
            return [];
        }

        $values = [];

        foreach ($result as $value) {
            $values[] = is_string($value) ? $value : (string) $value;
        }

        return $values;
    }

    public function sadd(string $key, mixed ...$members): int
    {
        if ($members === []) {
            throw new \InvalidArgumentException('SADD requires at least one member');
        }

        return (int) $this->command('SADD', $key, ...$members);
    }

    public function srem(string $key, mixed ...$members): int
    {
        if ($members === []) {
            return 0;
        }

        return (int) $this->command('SREM', $key, ...$members);
    }

    /**
     * @return list<string>
     */
    public function smembers(string $key): array
    {
        $result = $this->command('SMEMBERS', $key);

        if (!is_array($result)) {
            return [];
        }

        $values = [];

        foreach ($result as $member) {
            $values[] = is_string($member) ? $member : (string) $member;
        }

        return $values;
    }

    /**
     * @param array<int|string, mixed>|list<array{0: int|float, 1: string}> $membersScores score => member or list of [score, member] pairs
     */
    public function zadd(string $key, array $membersScores): int
    {
        if ($membersScores === []) {
            return 0;
        }

        if (array_is_list($membersScores) && is_array($membersScores[0] ?? null)) {
            return $this->zaddPairs($key, $membersScores);
        }

        $args = [$key];

        foreach ($membersScores as $score => $member) {
            $args[] = self::normalizeScore($score);
            $args[] = $member;
        }

        return (int) $this->command('ZADD', ...$args);
    }

    /**
     * @param array<string, int|float> $memberScores member => score
     */
    public function zaddMembers(string $key, array $memberScores): int
    {
        if ($memberScores === []) {
            return 0;
        }

        $args = [$key];

        foreach ($memberScores as $member => $score) {
            $args[] = self::normalizeScore($score);
            $args[] = $member;
        }

        return (int) $this->command('ZADD', ...$args);
    }

    /**
     * @param list<array{0: int|float, 1: string}> $pairs list of [score, member] pairs
     */
    public function zaddPairs(string $key, array $pairs): int
    {
        if ($pairs === []) {
            return 0;
        }

        $args = [$key];

        foreach ($pairs as $pair) {
            self::assertValidPair($pair);
            $args[] = self::normalizeScore($pair[0]);
            $args[] = $pair[1];
        }

        return (int) $this->command('ZADD', ...$args);
    }

    private static function assertValidPair(mixed $pair): void
    {
        if (!is_array($pair) || !array_key_exists(0, $pair) || !array_key_exists(1, $pair) || !is_string($pair[1])) {
            throw new \InvalidArgumentException('ZADD pairs must be [score, member] arrays');
        }
    }

    private static function normalizeScore(mixed $score): float
    {
        if (!is_int($score) && !is_float($score) && !is_numeric($score)) {
            throw new \InvalidArgumentException('ZADD score must be numeric');
        }

        $value = (float) $score;

        if (!is_finite($value)) {
            throw new \InvalidArgumentException('ZADD score must be finite');
        }

        return $value;
    }

    /**
     * @return list<string>|array<string, float>
     */
    public function zrange(string $key, int $start, int $stop, bool $withScores = false): array
    {
        $args = [$key, $start, $stop];

        if ($withScores) {
            $args[] = 'WITHSCORES';
        }

        $result = $this->command('ZRANGE', ...$args);

        if (!is_array($result)) {
            return [];
        }

        $items = array_values($result);

        if (!$withScores) {
            $members = [];

            foreach ($items as $member) {
                $members[] = is_string($member) ? $member : (string) $member;
            }

            return $members;
        }

        $scored = [];
        $count = count($items);

        if ($count > 0 && is_array($items[0])) {
            foreach ($items as $pair) {
                if (is_array($pair) && count($pair) >= 2) {
                    $pairValues = array_values($pair);
                    $scored[is_string($pairValues[0]) ? $pairValues[0] : (string) $pairValues[0]] = (float) $pairValues[1];
                }
            }

            return $scored;
        }

        for ($index = 0; $index + 1 < $count; $index += 2) {
            $member = $items[$index];
            $score = $items[$index + 1];
            $scored[is_string($member) ? $member : (string) $member] = (float) $score;
        }

        return $scored;
    }

    public function publish(string $channel, string $message): int
    {
        return (int) $this->command('PUBLISH', $channel, $message);
    }

    /**
     * @param list<string> $keys
     * @param list<mixed> $args
     */
    public function eval(string $script, array $keys = [], array $args = []): mixed
    {
        $commandArgs = [$script, count($keys)];

        foreach ($keys as $key) {
            $commandArgs[] = $key;
        }

        foreach ($args as $arg) {
            $commandArgs[] = $arg;
        }

        return $this->command('EVAL', ...$commandArgs);
    }

    /**
     * @param array<array-key, mixed> $commands
     * @return list<mixed>
     */
    public function pipeline(array $commands): array
    {
        $result = $this->execute(
            'PIPELINE',
            fn (): array => $this->pool->withConnection(
                static fn (RedisConnection $connection): array => $connection->pipeline($commands),
            ),
        );

        return array_values($result);
    }

    /**
     * @param callable(RedisTransaction): void $callback
     * @return list<mixed>
     */
    public function multi(callable $callback): array
    {
        $result = $this->execute(
            'MULTI',
            fn (): array => $this->pool->withConnection(
                static fn (RedisConnection $connection): array => $connection->multi($callback),
            ),
        );

        return array_values($result);
    }

    /**
     * @param list<string> $channels
     * @param callable(string, string): mixed $callback
     * @param list<string> $patterns
     */
    public function subscribe(array $channels, callable $callback, array $patterns = []): void
    {
        $this->execute('SUBSCRIBE', function () use ($channels, $callback, $patterns): void {
            $connection = $this->pool->acquire();

            try {
                $connection->subscribe($channels, $callback, $patterns);
            } finally {
                $connection->close();
                $this->pool->release($connection);
            }
        });
    }

    public function close(): void
    {
        $this->pool->close();
    }

    public function getPool(): RedisPool
    {
        return $this->pool;
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function execute(string $name, callable $operation): mixed
    {
        $wrapper = $this->commandWrapper;

        if ($wrapper === null) {
            return $operation();
        }

        /** @var T $result */
        $result = $wrapper($name, Closure::fromCallable($operation));

        return $result;
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : (string) $value;
    }

    /**
     * @return list<string>|null
     */
    private function normalizeNullableList(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (!is_array($value)) {
            return [];
        }

        $values = [];

        foreach ($value as $item) {
            $values[] = is_string($item) ? $item : (string) $item;
        }

        return $values;
    }
}
