<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Cache\CacheEntry;
use Renesans\Http\Cache\RedisResponseCacheStore;
use Renesans\Http\Cache\ResponseCacheMiddleware;
use Renesans\Http\Cache\ResponseCacheOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';

final class RedisResponseCacheStoreTest extends HttpTestCase
{
    /**
     * @return array{RedisClient, RedisResponseCacheStore}
     */
    private function createRedisStore(): array
    {
        $host = getenv('REDIS_HOST');
        $host = is_string($host) && $host !== '' ? $host : 'redis';
        $port = getenv('REDIS_PORT');
        $port = is_string($port) && $port !== '' ? (int) $port : 6379;

        $errno = 0;
        $errstr = '';
        $socket = @\stream_socket_client(\sprintf('tcp://%s:%d', $host, $port), $errno, $errstr, 0.25);

        if (!\is_resource($socket)) {
            $this->skipOrFailRedis(sprintf('Redis is not available at %s:%d: [%d] %s', $host, $port, $errno, $errstr));
        }

        \fclose($socket);

        $password = getenv('REDIS_PASSWORD');
        $database = getenv('REDIS_DB');

        $client = new RedisClient(
            new RedisOptions(
                host: $host,
                port: $port,
                password: is_string($password) && $password !== '' ? $password : null,
                database: is_string($database) && $database !== '' ? (int) $database : 15,
                connectTimeout: 0.5,
                commandTimeout: 2.0,
                clientName: 'renesans-http-cache-test',
                tls: false,
            ),
            null,
            $this->loop,
        );

        try {
            $ok = $this->inCoroutine(static fn (): bool => $client->ping(), 2.0);
        } catch (\Throwable $error) {
            try {
                $client->close();
            } catch (\Throwable) {
            }

            $this->skipOrFailRedis('Redis is not available: ' . $error->getMessage());
        }

        if (!$ok) {
            $client->close();
            $this->skipOrFailRedis('Redis is not available');
        }

        return [
            $client,
            new RedisResponseCacheStore($client, 'renesans:http:cache:test:' . bin2hex(random_bytes(8)) . ':'),
        ];
    }

    private function skipOrFailRedis(string $message): never
    {
        $required = getenv('RENESANS_TEST_REQUIRE_SERVICES');
        $requiredList = is_string($required) ? array_map('trim', explode(',', strtolower($required))) : [];
        $isRequired = in_array('1', $requiredList, true)
            || in_array('true', $requiredList, true)
            || in_array('all', $requiredList, true)
            || in_array('*', $requiredList, true)
            || in_array('redis', $requiredList, true);

        if ($isRequired) {
            self::fail($message);
        }

        self::markTestSkipped($message);
    }

    /**
     * @param list<string> $varyNames
     * @param array<string, string> $varyValues
     */
    private function entry(
        string $baseKey,
        string $body,
        ?float $expiresAt = null,
        array $varyNames = [],
        array $varyValues = [],
    ): CacheEntry {
        return new CacheEntry(
            $baseKey,
            'GET',
            'http',
            'localhost',
            '/resource',
            '/resource',
            $varyNames,
            $varyValues,
            200,
            'OK',
            '1.1',
            ['Content-Type' => ['text/plain']],
            $body,
            microtime(true),
            $expiresAt ?? microtime(true) + 60,
        );
    }

    #[Test]
    public function itStoresGetsExpiresRemovesAndClearsEntriesInRedis(): void
    {
        [$client, $store] = $this->createRedisStore();

        try {
            $this->inCoroutine(function () use ($store): void {
                $resolver = static fn (string $name): string => '';
                $baseKey = 'GET http://localhost/redis-item';

                self::assertTrue($store->put($this->entry($baseKey, 'body'), 10));
                self::assertSame('body', $store->get($baseKey, $resolver)?->body);
                self::assertSame(1, $store->count());

                $gzipBase = 'GET http://localhost/redis-vary';
                self::assertTrue($store->put(
                    $this->entry($gzipBase, 'gzip', null, ['accept-encoding'], ['accept-encoding' => 'gzip']),
                    10,
                ));
                self::assertTrue($store->put(
                    $this->entry($gzipBase, 'br', null, ['accept-encoding'], ['accept-encoding' => 'br']),
                    10,
                ));
                self::assertSame('gzip', $store->get($gzipBase, static fn (string $name): string => 'gzip')?->body);
                self::assertSame('br', $store->get($gzipBase, static fn (string $name): string => 'br')?->body);

                $expiringKey = 'GET http://localhost/redis-expiring';
                self::assertTrue($store->put($this->entry($expiringKey, 'short', microtime(true) + 0.02), 10));
                delay(0.05);
                self::assertNull($store->get($expiringKey, $resolver));
                self::assertGreaterThanOrEqual(1, $store->getExpiredCount());

                $removedBase = 'GET http://localhost/redis-remove';
                self::assertTrue($store->put($this->entry($removedBase, 'remove-me'), 10));
                self::assertSame(1, $store->removeWhere(static fn (CacheEntry $entry): bool => $entry->body === 'remove-me'));
                self::assertNull($store->get($removedBase, $resolver));

                $store->clear();
                self::assertSame(0, $store->count());
                self::assertNull($store->get($baseKey, $resolver));
            });
        } finally {
            try {
                $this->inCoroutine(static function () use ($store): void {
                    $store->clear();
                });
            } catch (\Throwable) {
            }

            $client->close();
        }
    }

    #[Test]
    public function itEvictsLeastRecentlyUsedEntriesFromRedis(): void
    {
        [$client, $store] = $this->createRedisStore();

        try {
            $this->inCoroutine(function () use ($store): void {
                $resolver = static fn (string $name): string => '';

                self::assertTrue($store->put($this->entry('GET http://localhost/a', 'a'), 2));
                self::assertTrue($store->put($this->entry('GET http://localhost/b', 'b'), 2));
                self::assertSame('a', $store->get('GET http://localhost/a', $resolver)?->body);
                self::assertTrue($store->put($this->entry('GET http://localhost/c', 'c'), 2));

                self::assertSame(2, $store->count());
                self::assertSame(1, $store->getEvictionCount());
                self::assertNull($store->get('GET http://localhost/b', $resolver));
                self::assertSame('a', $store->get('GET http://localhost/a', $resolver)->body);
                self::assertSame('c', $store->get('GET http://localhost/c', $resolver)?->body);
            });
        } finally {
            try {
                $this->inCoroutine(static function () use ($store): void {
                    $store->clear();
                });
            } catch (\Throwable) {
            }

            $client->close();
        }
    }

    #[Test]
    public function itSharesCachedResponsesBetweenMiddlewareInstances(): void
    {
        [$client, $store] = $this->createRedisStore();
        $calls = 0;
        $handler = new class ($calls) implements RequestHandlerInterface {
            public function __construct(private int &$calls)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->calls++;

                return new Response(200, ['Cache-Control' => 'max-age=60'], 'shared-body');
            }
        };

        try {
            $this->inCoroutine(function () use ($store, $handler, &$calls): void {
                $options = new ResponseCacheOptions(defaultTtl: 60);
                $first = new ResponseCacheMiddleware($options, $store);
                $second = new ResponseCacheMiddleware($options, $store);

                $miss = $first->process(new ServerRequest('GET', 'http://localhost/shared'), $handler);
                $hit = $second->process(new ServerRequest('GET', 'http://localhost/shared'), $handler);

                self::assertSame('MISS', $miss->getHeaderLine('X-Cache'));
                self::assertSame('HIT', $hit->getHeaderLine('X-Cache'));
                self::assertSame('shared-body', (string) $hit->getBody());
                self::assertSame(1, $calls);
                self::assertSame(1, $second->getStats()['hits']);
            });
        } finally {
            try {
                $this->inCoroutine(static function () use ($store): void {
                    $store->clear();
                });
            } catch (\Throwable) {
            }

            $client->close();
        }
    }
}
