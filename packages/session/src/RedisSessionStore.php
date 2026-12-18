<?php

declare(strict_types=1);

namespace Renesans\Session;

use InvalidArgumentException;
use Renesans\Redis\RedisClient;

final class RedisSessionStore implements SessionStoreInterface
{
    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1000000;

    private const string ID_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

    private readonly string $prefix;

    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:session:',
        ?\Closure $clock = null,
    ) {
        if ($prefix === '') {
            throw new InvalidArgumentException('Redis session prefix must not be empty');
        }

        $this->prefix = $prefix;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function read(string $id): ?array
    {
        if (!self::isValidId($id)) {
            return null;
        }

        $key = $this->redisKey($id);
        $raw = $this->execute(fn (): mixed => $this->redis->get($key));

        if ($raw === null) {
            return null;
        }

        if (!is_string($raw)) {
            $this->execute(fn (): mixed => $this->redis->del($key));

            return null;
        }

        $envelope = SessionCodec::decodeEnvelope($raw);

        if ($envelope === null || $envelope['expiresAt'] <= $this->now()) {
            $this->execute(fn (): mixed => $this->redis->del($key));

            return null;
        }

        return $envelope['data'];
    }

    public function write(string $id, array $data, int $ttlSeconds): void
    {
        self::assertValidId($id);

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session TTL must be positive');
        }

        $expiresAt = $this->now() + $ttlSeconds;

        try {
            $payload = SessionCodec::encodeEnvelope($data, $expiresAt);
        } catch (InvalidArgumentException $error) {
            throw new SessionStoreException('Unable to encode session data', 0, $error);
        }

        $key = $this->redisKey($id);
        $this->execute(fn (): mixed => $this->redis->setex($key, $ttlSeconds, $payload));
    }

    public function destroy(string $id): void
    {
        self::assertValidId($id);
        $key = $this->redisKey($id);
        $this->execute(fn (): mixed => $this->redis->del($key));
    }

    public function gc(int $maxLifetimeSeconds): int
    {
        if ($maxLifetimeSeconds < 0) {
            throw new InvalidArgumentException('Session GC max lifetime must not be negative');
        }

        $pattern = $this->globPattern();
        $cursor = '0';
        $iterations = 0;
        $now = $this->now();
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
                throw new SessionStoreException('Redis SCAN returned an unexpected response');
            }

            $cursorRaw = $response[0];

            if (!is_string($cursorRaw) && !is_int($cursorRaw)) {
                throw new SessionStoreException('Redis SCAN returned an unexpected cursor');
            }

            $cursor = (string) $cursorRaw;
            $keys = [];

            foreach ($response[1] as $key) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
            }

            foreach ($keys as $key) {
                $raw = $this->execute(fn (): mixed => $this->redis->get($key));

                if ($raw === null) {
                    continue;
                }

                $envelope = is_string($raw) ? SessionCodec::decodeEnvelope($raw) : null;

                if ($envelope !== null && $envelope['expiresAt'] > $now) {
                    continue;
                }

                $deleted = $this->execute(fn (): mixed => $this->redis->del($key));

                if (is_int($deleted) && $deleted > 0) {
                    $removed++;
                }
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new SessionStoreException('Redis SCAN exceeded the maximum number of iterations');
            }
        } while ($cursor !== '0');

        return $removed;
    }

    /**
     * @param \Closure(): mixed $callback
     */
    private function execute(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (SessionStoreException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new SessionStoreException('Redis session operation failed: ' . $error->getMessage(), 0, $error);
        }
    }

    private function redisKey(string $id): string
    {
        return $this->prefix . $id;
    }

    private function globPattern(): string
    {
        $escaped = '';

        foreach (str_split($this->prefix) as $character) {
            if (in_array($character, ['*', '?', '[', ']', '\\'], true)) {
                $escaped .= '\\';
            }

            $escaped .= $character;
        }

        return $escaped . '*';
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private static function isValidId(string $id): bool
    {
        $length = strlen($id);

        return $length >= 1 && $length <= 128 && strspn($id, self::ID_CHARS) === $length;
    }

    private static function assertValidId(string $id): void
    {
        if (!self::isValidId($id)) {
            throw new InvalidSessionException('Invalid session ID');
        }
    }
}
