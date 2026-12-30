<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use Closure;
use InvalidArgumentException;
use Renesans\Redis\Exception\RedisException;
use Renesans\Redis\RedisClient;
use Renesans\WebAuthn\Internal\RedisStoreCodec;

final class RedisChallengeStore implements ChallengeStoreInterface
{
    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1000000;

    private const int KEY_CACHE_LIMIT = 256;

    private const string CLEANUP_SCRIPT = <<<'LUA'
local now = tonumber(ARGV[1])
local removed = 0
for i = 1, #KEYS do
    local raw = redis.call('GET', KEYS[i])
    if raw then
        local expired = true
        local ok, decoded = pcall(cjson.decode, raw)
        if ok and type(decoded) == 'table' then
            local expiresAt = decoded.expiresAt
            if type(expiresAt) == 'number' and now < expiresAt then
                expired = false
            end
        end
        if expired then
            removed = removed + redis.call('DEL', KEYS[i])
        end
    end
end
return removed
LUA;

    private const string CONSUME_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if raw then
    redis.call('DEL', KEYS[1])
end
return raw
LUA;

    private readonly string $prefix;

    private readonly string $scanPattern;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @var array<string, string>
     */
    private array $keyCache = [];

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:webauthn:challenge:',
        ?Closure $clock = null,
    ) {
        if ($prefix === '') {
            throw new InvalidArgumentException('WebAuthn challenge Redis prefix must not be empty.');
        }

        $this->prefix = $prefix;
        $this->scanPattern = self::globPattern($prefix);
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function store(string $challenge, ChallengeData $data, int $ttl): void
    {
        if ($challenge === '') {
            throw new ChallengeException('Challenge must not be empty.');
        }

        if ($ttl < 1) {
            throw new ChallengeException('Challenge TTL must be at least one second.');
        }

        $now = $this->now();
        $expiresAt = $now + $ttl;

        try {
            $payload = RedisStoreCodec::encodeChallengeForStore($data, $challenge, $now, $expiresAt);
        } catch (InvalidArgumentException $exception) {
            throw new ChallengeException('Unable to encode challenge data.', 0, $exception);
        }

        $stored = $this->execute(fn (): bool => $this->redis->setex($this->keyFor($challenge), $ttl, $payload));

        if (!$stored) {
            throw new ChallengeException('Challenge store failed to persist challenge.');
        }
    }

    public function consume(string $challenge, ?int $now = null): ?ChallengeData
    {
        $raw = $this->execute(
            fn (): mixed => $this->redis->eval(self::CONSUME_SCRIPT, [$this->keyFor($challenge)], []),
        );

        if ($raw === null || $raw === false) {
            return null;
        }

        if (!is_string($raw)) {
            throw new ChallengeException('Challenge store returned an unexpected response.');
        }

        try {
            $data = RedisStoreCodec::decodeChallenge($raw);
        } catch (InvalidArgumentException $exception) {
            throw new ChallengeException('Stored challenge data is invalid.', 0, $exception);
        }

        $currentTime = $now ?? $this->now();

        if ($currentTime >= $data->expiresAt) {
            return null;
        }

        return $data;
    }

    public function cleanup(?int $now = null): int
    {
        $currentTime = $now ?? $this->now();
        $pattern = $this->scanPattern;
        $cursor = '0';
        $iterations = 0;
        $removed = 0;

        do {
            $response = $this->execute(
                fn (): mixed => $this->redis->command('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT),
            );

            if (
                !is_array($response)
                || !array_key_exists(0, $response)
                || !array_key_exists(1, $response)
                || !is_array($response[1])
            ) {
                throw new ChallengeException('Challenge store SCAN returned an unexpected response.');
            }

            $cursorRaw = $response[0];

            if (!is_string($cursorRaw) && !is_int($cursorRaw)) {
                throw new ChallengeException('Challenge store SCAN returned an unexpected cursor.');
            }

            $cursor = (string) $cursorRaw;
            $keys = [];

            foreach ($response[1] as $key) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
            }

            if ($keys !== []) {
                $deleted = $this->execute(
                    fn (): mixed => $this->redis->eval(self::CLEANUP_SCRIPT, $keys, [$currentTime]),
                );
                $removed += $this->intValue($deleted);
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new ChallengeException('Challenge store SCAN exceeded the maximum number of iterations.');
            }
        } while ($cursor !== '0');

        return $removed;
    }

    public function keyPrefix(): string
    {
        return $this->prefix;
    }

    private function keyFor(string $challenge): string
    {
        if (isset($this->keyCache[$challenge])) {
            return $this->keyCache[$challenge];
        }

        $key = $this->prefix . hash('sha256', $challenge);

        if (count($this->keyCache) >= self::KEY_CACHE_LIMIT) {
            $oldest = array_key_first($this->keyCache);
            unset($this->keyCache[$oldest]);
        }

        $this->keyCache[$challenge] = $key;

        return $key;
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        throw new ChallengeException('Challenge store returned a non-integer response.');
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private function execute(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (RedisException $exception) {
            throw new ChallengeException('Challenge store operation failed.', 0, $exception);
        }
    }

    private static function globPattern(string $prefix): string
    {
        $escaped = '';

        foreach (str_split($prefix) as $character) {
            if (in_array($character, ['*', '?', '[', ']', '\\'], true)) {
                $escaped .= '\\';
            }

            $escaped .= $character;
        }

        return $escaped . '*';
    }
}
