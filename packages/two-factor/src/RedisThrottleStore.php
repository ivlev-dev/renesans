<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Renesans\Redis\Exception\RedisException;
use Renesans\Redis\RedisClient;

final class RedisThrottleStore implements ThrottleStoreInterface
{
    private const string HIT_SCRIPT = <<<'LUA'
local current = redis.call('GET', KEYS[1])
local attempts = 0
if current then
    attempts = tonumber(current) or 0
end
attempts = attempts + 1
redis.call('SET', KEYS[1], tostring(attempts), 'EX', tonumber(ARGV[1]))
return attempts
LUA;

    public function __construct(
        private readonly RedisClient $redis,
        private readonly string $prefix = 'renesans:two_factor:throttle:',
    ) {
        if ($prefix === '' || str_contains($prefix, "\0")) {
            throw new \InvalidArgumentException('Redis throttle prefix must be non-empty without null bytes.');
        }
    }

    public function hit(string $key, int $decaySeconds, int $now): int
    {
        if ($decaySeconds < 1) {
            $decaySeconds = 1;
        }

        try {
            $result = $this->redis->eval(self::HIT_SCRIPT, [$this->prefix . hash('sha256', $key)], [$decaySeconds]);
        } catch (RedisException $error) {
            throw new TwoFactorException('Two-factor throttle store operation failed.', 0, $error);
        }

        if (is_int($result)) {
            return $result;
        }

        if (is_string($result) && ctype_digit($result)) {
            return (int) $result;
        }

        throw new TwoFactorException('Two-factor throttle store returned an unexpected response.');
    }

    public function clear(string $key): void
    {
        try {
            $this->redis->del($this->prefix . hash('sha256', $key));
        } catch (RedisException $error) {
            throw new TwoFactorException('Two-factor throttle store operation failed.', 0, $error);
        }
    }
}
