<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store\Redis;

use Closure;
use InvalidArgumentException;
use Renesans\OAuth2\Server\Store\StoreException;
use Renesans\Redis\RedisClient;

abstract class AbstractRedisStore
{
    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1000000;

    private readonly Closure $clock;

    protected function __construct(
        protected readonly RedisClient $redis,
        protected readonly string $prefix,
        ?Closure $clock,
    ) {
        if (trim($prefix) === '') {
            throw new InvalidArgumentException('Redis OAuth2 store prefix must not be empty');
        }

        $this->clock = $clock ?? static fn (): int => time();
    }

    protected function key(string $suffix): string
    {
        return $this->prefix . $suffix;
    }

    protected function now(): int
    {
        return ($this->clock)();
    }

    /**
     * @return list<string>
     */
    protected function scanKeys(string $suffix): array
    {
        $pattern = $this->globPattern($suffix);
        $cursor = '0';
        $iterations = 0;
        $keys = [];

        do {
            $response = $this->execute(
                fn (): mixed => $this->redis->command('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT),
                'Failed to scan Redis OAuth2 keys',
            );

            if (
                !is_array($response)
                || !array_key_exists(0, $response)
                || !array_key_exists(1, $response)
                || !is_array($response[1])
            ) {
                throw new StoreException('Redis SCAN returned an unexpected response');
            }

            $cursorRaw = $response[0];

            if (!is_string($cursorRaw) && !is_int($cursorRaw)) {
                throw new StoreException('Redis SCAN returned an unexpected cursor');
            }

            $cursor = (string) $cursorRaw;

            foreach ($response[1] as $key) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new StoreException('Redis SCAN exceeded the maximum number of iterations');
            }
        } while ($cursor !== '0');

        return $keys;
    }

    protected function scanCount(string $suffix): int
    {
        $pattern = $this->globPattern($suffix);
        $cursor = '0';
        $iterations = 0;
        $count = 0;

        do {
            $response = $this->execute(
                fn (): mixed => $this->redis->command('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT),
                'Failed to scan Redis OAuth2 keys',
            );

            if (
                !is_array($response)
                || !array_key_exists(0, $response)
                || !array_key_exists(1, $response)
                || !is_array($response[1])
            ) {
                throw new StoreException('Redis SCAN returned an unexpected response');
            }

            $cursorRaw = $response[0];

            if (!is_string($cursorRaw) && !is_int($cursorRaw)) {
                throw new StoreException('Redis SCAN returned an unexpected cursor');
            }

            $cursor = (string) $cursorRaw;
            $count += count($response[1]);
            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new StoreException('Redis SCAN exceeded the maximum number of iterations');
            }
        } while ($cursor !== '0');

        return $count;
    }

    protected function pipelineString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }

    protected function redisInt(?string $value): ?int
    {
        if ($value === null || preg_match('/^-?\d+$/D', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    protected function execute(Closure $operation, string $message): mixed
    {
        try {
            return $operation();
        } catch (StoreException $error) {
            throw $error;
        } catch (InvalidArgumentException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new StoreException($message, 0, $error);
        }
    }

    private function globPattern(string $suffix): string
    {
        $pattern = $this->prefix . $suffix;
        $escaped = '';

        foreach (str_split($pattern) as $character) {
            if (in_array($character, ['*', '?', '[', ']', '\\'], true)) {
                $escaped .= '\\';
            }

            $escaped .= $character;
        }

        return $escaped . '*';
    }
}
