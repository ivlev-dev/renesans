<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Dpop;

use Closure;
use InvalidArgumentException;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\StoreException;
use Renesans\Redis\RedisClient;
use Throwable;

final class RedisDpopReplayStore implements DpopReplayStoreInterface
{
    private readonly string $dpopPrefix;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:oauth2:',
        ?Closure $clock = null,
    ) {
        if (trim($prefix) === '') {
            throw new InvalidArgumentException('DPoP replay store prefix must not be empty');
        }

        $this->dpopPrefix = $prefix . 'dpop:';
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function consume(string $jti, int $expiresAt): bool
    {
        if ($jti === '') {
            throw new InvalidArgumentException('DPoP jti must not be empty');
        }

        $ttl = $expiresAt - $this->now();

        if ($ttl <= 0) {
            return false;
        }

        $key = $this->dpopPrefix . TokenGenerator::hash($jti);

        try {
            $result = $this->redis->command('SET', $key, '1', 'NX', 'EX', $ttl);
        } catch (Throwable $exception) {
            throw new StoreException('Failed to store DPoP replay marker in Redis', 0, $exception);
        }

        return $result === 'OK' || $result === true;
    }

    public function purge(?int $now = null): void
    {
        $pattern = $this->escapeGlob($this->dpopPrefix) . '*';

        try {
            $cursor = '0';

            do {
                $response = $this->redis->command('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', 200);

                if (!is_array($response) || !isset($response[0], $response[1]) || !is_array($response[1])) {
                    throw new StoreException('Redis SCAN returned an unexpected response');
                }

                $cursor = (string) $response[0];

                foreach ($response[1] as $key) {
                    if (!is_string($key)) {
                        continue;
                    }

                    $ttl = $this->redis->ttl($key);

                    if ($ttl < 0) {
                        $this->redis->del($key);
                    }
                }
            } while ($cursor !== '0');
        } catch (StoreException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new StoreException('Failed to purge DPoP replay markers in Redis', 0, $exception);
        }
    }

    public function count(?int $now = null): int
    {
        $pattern = $this->escapeGlob($this->dpopPrefix) . '*';
        $cursor = '0';
        $count = 0;

        try {
            do {
                $response = $this->redis->command('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', 200);

                if (!is_array($response) || !isset($response[0], $response[1]) || !is_array($response[1])) {
                    throw new StoreException('Redis SCAN returned an unexpected response');
                }

                $cursor = (string) $response[0];
                $count += count($response[1]);
            } while ($cursor !== '0');
        } catch (StoreException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new StoreException('Failed to count DPoP replay markers in Redis', 0, $exception);
        }

        return $count;
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private function escapeGlob(string $value): string
    {
        $escaped = '';

        foreach (str_split($value) as $character) {
            if (in_array($character, ['*', '?', '[', ']', '\\'], true)) {
                $escaped .= '\\';
            }

            $escaped .= $character;
        }

        return $escaped;
    }
}
