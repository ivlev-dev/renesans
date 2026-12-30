<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

use Renesans\Redis\Exception\CoroutineRequiredException;
use Renesans\Redis\Exception\RedisException;
use Renesans\Redis\RedisClient;
use Renesans\Scheduler\Exception\InvalidSchedulerException;
use Renesans\Scheduler\Exception\SchedulerStoreException;

final class RedisSchedulerStore implements SchedulerStoreInterface, SchedulerLockRenewalInterface
{
    private const string CLAIM_SCRIPT = <<<'LUA'
local current = redis.call('GET', KEYS[1])
local now = tonumber(ARGV[1])
if current then
    local previous = tonumber(current)
    if previous and math.floor(previous / 60) == math.floor(now / 60) then
        return 0
    end
end
redis.call('SET', KEYS[1], ARGV[1])
return 1
LUA;

    private const string RELEASE_SCRIPT = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
    return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    private const string RENEW_SCRIPT = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
    return redis.call('EXPIRE', KEYS[1], ARGV[2])
end
return 0
LUA;

    public function __construct(
        private readonly RedisClient $client,
        private readonly string $keyPrefix = 'renesans:scheduler:',
    ) {
        if (\trim($this->keyPrefix) === '') {
            throw new InvalidSchedulerException('Scheduler Redis key prefix must not be empty');
        }
    }

    public function claimRun(string $taskName, int $timestamp): bool
    {
        $this->assertTaskName($taskName);

        try {
            $result = $this->client->eval(
                self::CLAIM_SCRIPT,
                [$this->keyPrefix . 'last:' . $taskName],
                [$timestamp],
            );
        } catch (RedisException|CoroutineRequiredException $error) {
            throw new SchedulerStoreException('Scheduler Redis store command failed', 0, $error);
        }

        return (int) $result === 1;
    }

    public function lastRun(string $taskName): ?int
    {
        $this->assertTaskName($taskName);

        try {
            $value = $this->client->get($this->keyPrefix . 'last:' . $taskName);
        } catch (RedisException|CoroutineRequiredException $error) {
            throw new SchedulerStoreException('Scheduler Redis store command failed', 0, $error);
        }

        if ($value === null) {
            return null;
        }

        if (\preg_match('/^-?\d+$/', $value) !== 1) {
            throw new SchedulerStoreException('Stored last run value is not a valid timestamp');
        }

        return (int) $value;
    }

    public function clearRun(string $taskName): void
    {
        $this->assertTaskName($taskName);

        try {
            $this->client->del($this->keyPrefix . 'last:' . $taskName);
        } catch (RedisException|CoroutineRequiredException $error) {
            throw new SchedulerStoreException('Scheduler Redis store command failed', 0, $error);
        }
    }

    public function acquireLock(string $taskName, string $owner, int $ttlSeconds): bool
    {
        $this->assertTaskName($taskName);
        $this->assertOwner($owner);
        $this->assertTtl($ttlSeconds);

        try {
            $result = $this->client->command(
                'SET',
                $this->keyPrefix . 'lock:' . $taskName,
                $owner,
                'NX',
                'EX',
                $ttlSeconds,
            );
        } catch (RedisException|CoroutineRequiredException $error) {
            throw new SchedulerStoreException('Scheduler Redis store command failed', 0, $error);
        }

        return $result === 'OK' || $result === true;
    }

    public function renewLock(string $taskName, string $owner, int $ttlSeconds): bool
    {
        $this->assertTaskName($taskName);
        $this->assertOwner($owner);
        $this->assertTtl($ttlSeconds);

        try {
            $result = $this->client->eval(
                self::RENEW_SCRIPT,
                [$this->keyPrefix . 'lock:' . $taskName],
                [$owner, $ttlSeconds],
            );
        } catch (RedisException|CoroutineRequiredException $error) {
            throw new SchedulerStoreException('Scheduler Redis store command failed', 0, $error);
        }

        return (int) $result === 1;
    }

    public function releaseLock(string $taskName, string $owner): bool
    {
        $this->assertTaskName($taskName);
        $this->assertOwner($owner);

        try {
            $result = $this->client->eval(
                self::RELEASE_SCRIPT,
                [$this->keyPrefix . 'lock:' . $taskName],
                [$owner],
            );
        } catch (RedisException|CoroutineRequiredException $error) {
            throw new SchedulerStoreException('Scheduler Redis store command failed', 0, $error);
        }

        return (int) $result === 1;
    }

    public function isLocked(string $taskName): bool
    {
        $this->assertTaskName($taskName);

        try {
            $count = $this->client->exists($this->keyPrefix . 'lock:' . $taskName);
        } catch (RedisException|CoroutineRequiredException $error) {
            throw new SchedulerStoreException('Scheduler Redis store command failed', 0, $error);
        }

        return $count > 0;
    }

    public function keyPrefix(): string
    {
        return $this->keyPrefix;
    }

    private function assertTaskName(string $taskName): void
    {
        if (\trim($taskName) === '') {
            throw new InvalidSchedulerException('Task name must not be empty');
        }
    }

    private function assertOwner(string $owner): void
    {
        if (\trim($owner) === '') {
            throw new InvalidSchedulerException('Lock owner must not be empty');
        }
    }

    private function assertTtl(int $ttlSeconds): void
    {
        if ($ttlSeconds <= 0) {
            throw new InvalidSchedulerException('Lock TTL must be a positive number of seconds');
        }
    }
}
