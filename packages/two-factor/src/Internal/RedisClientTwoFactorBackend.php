<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Internal;

use Renesans\Redis\RedisClient;

/**
 * Atomic Redis operations for RedisTwoFactorStore via Lua scripts.
 *
 * @internal
 */
final class RedisClientTwoFactorBackend implements RedisTwoFactorBackendInterface
{
    private const string SAVE_FIELD_SCRIPT = <<<'LUA'
redis.call('HSET', KEYS[1], ARGV[1], ARGV[2], 'updated_at', ARGV[3])
redis.call('HSETNX', KEYS[1], 'created_at', ARGV[3])
return 1
LUA;

    private const string CLEAR_FIELD_SCRIPT = <<<'LUA'
redis.call('HDEL', KEYS[1], ARGV[1])
redis.call('HSET', KEYS[1], 'updated_at', ARGV[2])
return 1
LUA;

    private const string ENABLE_SCRIPT = <<<'LUA'
if redis.call('HEXISTS', KEYS[1], 'secret') == 0 then
    return 0
end
redis.call('HSET', KEYS[1], 'enabled', '1', 'enabled_at', ARGV[1], 'updated_at', ARGV[1])
return 1
LUA;

    private const string DISABLE_SCRIPT = <<<'LUA'
redis.call('HDEL', KEYS[1], 'enabled', 'enabled_at')
redis.call('HSET', KEYS[1], 'updated_at', ARGV[1])
return 1
LUA;

    public function __construct(private readonly RedisClient $redis)
    {
    }

    public function hget(string $key, string $field): ?string
    {
        return $this->redis->hget($key, $field);
    }

    public function hmget(string $key, string ...$fields): array
    {
        return $this->redis->hmget($key, ...$fields);
    }

    public function saveField(string $key, string $field, string $value, int $now): void
    {
        $this->redis->eval(self::SAVE_FIELD_SCRIPT, [$key], [$field, $value, (string) $now]);
    }

    public function clearField(string $key, string $field, int $now): void
    {
        $this->redis->eval(self::CLEAR_FIELD_SCRIPT, [$key], [$field, (string) $now]);
    }

    public function enable(string $key, int $now): bool
    {
        return (int) $this->redis->eval(self::ENABLE_SCRIPT, [$key], [(string) $now]) === 1;
    }

    public function disable(string $key, int $now): void
    {
        $this->redis->eval(self::DISABLE_SCRIPT, [$key], [(string) $now]);
    }

    public function delete(string $key): void
    {
        $this->redis->del($key);
    }
}
