<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

require_once __DIR__ . '/RedisTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Future;
use Renesans\Redis\Exception\CommandException;
use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\Exception\CoroutineRequiredException;
use Renesans\Redis\Exception\TimeoutException;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisConnection;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPool;
use Renesans\Redis\RedisPoolOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class ClientIntegrationTest extends RedisTestCase
{
    #[Test]
    public function facadeRequiresCoroutine(): void
    {
        $client = $this->createClient();

        $this->expectException(CoroutineRequiredException::class);
        $client->ping();
    }

    #[Test]
    public function executesStringAndExpiryCommands(): void
    {
        $client = $this->createClient();
        $key = $this->key('string');
        $counter = $this->key('counter');
        $second = $this->key('second');

        $result = $this->runInCoroutine(function () use ($client, $key, $counter, $second): array {
            return [
                'ping' => $client->ping(),
                'set' => $client->set($key, 'value'),
                'get' => $client->get($key),
                'setWithTtl' => $client->set($key, 'with-ttl', 100),
                'ttl' => $client->ttl($key),
                'setex' => $client->setex($second, 100, 'ex'),
                'exists' => $client->exists($key, $second, $this->key('missing')),
                'expire' => $client->expire($second, 200),
                'ttlAfterExpire' => $client->ttl($second),
                'incr' => $client->incr($counter),
                'incrAgain' => $client->incr($counter),
                'incrBy' => $client->incr($counter, 5),
                'decr' => $client->decr($counter),
                'decrBy' => $client->decr($counter, 2),
                'del' => $client->del($key, $second),
                'missing' => $client->get($key),
                'existsAfter' => $client->exists($key),
            ];
        });

        self::assertTrue($result['ping']);
        self::assertTrue($result['set']);
        self::assertSame('value', $result['get']);
        self::assertTrue($result['setWithTtl']);
        self::assertGreaterThan(0, $result['ttl']);
        self::assertLessThanOrEqual(100, $result['ttl']);
        self::assertTrue($result['setex']);
        self::assertSame(2, $result['exists']);
        self::assertTrue($result['expire']);
        self::assertGreaterThan(100, $result['ttlAfterExpire']);
        self::assertSame(1, $result['incr']);
        self::assertSame(2, $result['incrAgain']);
        self::assertSame(7, $result['incrBy']);
        self::assertSame(6, $result['decr']);
        self::assertSame(4, $result['decrBy']);
        self::assertSame(2, $result['del']);
        self::assertNull($result['missing']);
        self::assertSame(0, $result['existsAfter']);
    }

    #[Test]
    public function executesHashListSetSortedSetAndEvalCommands(): void
    {
        $client = $this->createClient();
        $hash = $this->key('hash');
        $list = $this->key('list');
        $set = $this->key('set');
        $zset = $this->key('zset');
        $evalKey = $this->key('eval');

        $result = $this->runInCoroutine(function () use ($client, $hash, $list, $set, $zset, $evalKey): array {
            return [
                'hset' => $client->hset($hash, ['a' => '1', 'b' => '2']),
                'hget' => $client->hget($hash, 'a'),
                'hgetMissing' => $client->hget($hash, 'missing'),
                'hmget' => $client->hmget($hash, 'a', 'b', 'missing'),
                'hgetall' => $client->hgetall($hash),
                'hdel' => $client->hdel($hash, 'a', 'missing'),
                'hgetallAfter' => $client->hgetall($hash),
                'lpush' => $client->lpush($list, 'first', 'second'),
                'rpush' => $client->rpush($list, 'third'),
                'lrange' => $client->lrange($list, 0, -1),
                'lpop' => $client->lpop($list),
                'rpop' => $client->rpop($list),
                'lrangeAfter' => $client->lrange($list, 0, -1),
                'sadd' => $client->sadd($set, 'a', 'b', 'c'),
                'smembers' => $client->smembers($set),
                'srem' => $client->srem($set, 'b', 'missing'),
                'smembersAfter' => $client->smembers($set),
                'zadd' => $client->zadd($zset, [2 => 'two', 1 => 'one']),
                'zrange' => $client->zrange($zset, 0, -1),
                'zrangeWithScores' => $client->zrange($zset, 0, -1, true),
                'eval' => $client->eval('return {KEYS[1], ARGV[1], tonumber(ARGV[2]) + 1}', [$evalKey], ['x', 1]),
            ];
        });

        self::assertSame(2, $result['hset']);
        self::assertSame('1', $result['hget']);
        self::assertNull($result['hgetMissing']);
        self::assertSame(['1', '2', null], $result['hmget']);
        self::assertSame(['a' => '1', 'b' => '2'], $result['hgetall']);
        self::assertSame(1, $result['hdel']);
        self::assertSame(['b' => '2'], $result['hgetallAfter']);
        self::assertSame(2, $result['lpush']);
        self::assertSame(3, $result['rpush']);
        self::assertSame(['second', 'first', 'third'], $result['lrange']);
        self::assertSame('second', $result['lpop']);
        self::assertSame('third', $result['rpop']);
        self::assertSame(['first'], $result['lrangeAfter']);
        self::assertSame(3, $result['sadd']);
        $members = $result['smembers'];
        sort($members);
        self::assertSame(['a', 'b', 'c'], $members);
        self::assertSame(1, $result['srem']);
        $membersAfter = $result['smembersAfter'];
        sort($membersAfter);
        self::assertSame(['a', 'c'], $membersAfter);
        self::assertSame(2, $result['zadd']);
        self::assertSame(['one', 'two'], $result['zrange']);
        self::assertSame(['one' => 1.0, 'two' => 2.0], $result['zrangeWithScores']);
        self::assertSame([$evalKey, 'x', 2], $result['eval']);
    }

    #[Test]
    public function normalizesHgetallAndZrangeResponses(): void
    {
        $client = $this->createClient();
        $hash = $this->key('resp2-hash');
        $zset = $this->key('resp2-zset');

        $result = $this->runInCoroutine(function () use ($client, $hash, $zset): array {
            $connection = $client->getPool()->withConnection(
                static function (RedisConnection $connection) use ($client, $hash, $zset): array {
                    $connection->command('HSET', $hash, 'a', '1', 'b', '2');
                    $connection->command('ZADD', $zset, 1, 'one', 2, 'two');

                    return [
                        'hgetall' => $client->hgetall($hash),
                        'zrange' => $client->zrange($zset, 0, -1, true),
                    ];
                },
            );

            return $connection;
        });

        self::assertSame(['a' => '1', 'b' => '2'], $result['hgetall']);
        self::assertSame(['one' => 1.0, 'two' => 2.0], $result['zrange']);
    }

    #[Test]
    public function pipelineAndMultiWorkThroughFacade(): void
    {
        $client = $this->createClient();
        $pipelineKey = $this->key('pipeline');
        $multiKey = $this->key('multi');

        $result = $this->runInCoroutine(function () use ($client, $pipelineKey, $multiKey): array {
            $pipeline = $client->pipeline([
                ['SET', $pipelineKey, 'v'],
                ['NO_SUCH_COMMAND'],
                ['GET', $pipelineKey],
            ]);

            $multi = $client->multi(static function ($transaction) use ($multiKey): void {
                $transaction->queue('SET', $multiKey, '1');
                $transaction->queue('INCR', $multiKey);
            });

            return [
                'pipeline' => $pipeline,
                'multi' => $multi,
                'multiValue' => $client->get($multiKey),
            ];
        });

        self::assertSame('OK', $result['pipeline'][0]);
        self::assertInstanceOf(CommandException::class, $result['pipeline'][1]);
        self::assertSame('v', $result['pipeline'][2]);
        self::assertSame(['OK', 2], $result['multi']);
        self::assertSame('2', $result['multiValue']);
    }

    #[Test]
    public function throwsCommandExceptionForUnknownCommandAndWrongType(): void
    {
        $client = $this->createClient();
        $key = $this->key('error');

        try {
            $this->runInCoroutine(static fn (): mixed => $client->command('NO_SUCH_COMMAND'));
            self::fail('Expected CommandException');
        } catch (CommandException $error) {
            self::assertSame('ERR', $error->errorType);
        }

        $this->runInCoroutine(static function () use ($client, $key): void {
            $client->set($key, 'string');

            try {
                $client->lpush($key, 'value');
                self::fail('Expected WRONGTYPE CommandException');
            } catch (CommandException $error) {
                self::assertSame('WRONGTYPE', $error->errorType);
            }
        });
    }

    #[Test]
    public function subscribeUsesDedicatedConnectionAndReleasesItFromPool(): void
    {
        $subscriber = $this->createClient();
        $publisherOptions = $this->redisOptions();
        $channel = $this->key('client-channel');
        $received = [];

        $subscribeFuture = async(function () use ($subscriber, $channel, &$received): void {
            $subscriber->subscribe([$channel], static function (string $receivedChannel, string $message) use (&$received): ?bool {
                $received[] = [$receivedChannel, $message];

                return count($received) >= 2 ? false : null;
            });
        });

        $publishFuture = async(function () use ($publisherOptions, $channel): void {
            $publisher = new RedisClient($publisherOptions, null, $this->loop);

            try {
                $deadline = hrtime(true) + 3_000_000_000;
                $published = 0;

                while ($published < 2) {
                    if (hrtime(true) >= $deadline) {
                        throw new \RuntimeException('Failed to publish to subscriber in time');
                    }

                    $message = $published === 0 ? 'one' : 'two';

                    if ($publisher->publish($channel, $message) >= 1) {
                        $published++;
                        continue;
                    }

                    delay(0.01);
                }
            } finally {
                $publisher->close();
            }
        });

        $this->awaitFuture(Future::all([$subscribeFuture, $publishFuture]), 5.0);

        self::assertSame([[$channel, 'one'], [$channel, 'two']], $received);
        $stats = $subscriber->getPool()->stats();
        self::assertSame(0, $stats['created']);
        self::assertSame(0, $stats['idle']);
        self::assertSame(0, $stats['active']);
    }

    #[Test]
    public function acceptsPoolAsTarget(): void
    {
        $pool = $this->trackPool(
            new RedisPool($this->redisOptions(), new RedisPoolOptions(maxConnections: 2), $this->loop),
        );
        $client = $this->trackClient(new RedisClient($pool, null, $this->loop));

        self::assertSame($pool, $client->getPool());
        self::assertTrue($this->runInCoroutine(static fn (): bool => $client->ping()));
        self::assertSame(1, $pool->stats()['created']);
    }

    #[Test]
    public function connectToClosedPortThrowsConnectionException(): void
    {
        $options = new RedisOptions(
            host: '127.0.0.1',
            port: 1,
            database: 15,
            connectTimeout: 1.0,
            commandTimeout: 1.0,
            clientName: 'renesans-redis-test',
        );

        $this->expectException(ConnectionException::class);

        $this->runInCoroutine(fn (): RedisConnection => RedisConnection::connect($options, $this->loop));
    }

    #[Test]
    public function commandTimeoutThrowsTimeoutExceptionThroughClient(): void
    {
        $client = $this->createClient($this->redisOptions(['command_timeout' => 0.3]));
        $startedAt = hrtime(true);

        try {
            $this->runInCoroutine(
                static fn (): mixed => $client->command('BLPOP', 'renesans:redis:test:never:list', 5),
            );
            self::fail('Expected TimeoutException');
        } catch (TimeoutException) {
            self::addToAssertionCount(1);
        }

        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
        self::assertGreaterThanOrEqual(0.2, $elapsed);
        self::assertLessThan(2.0, $elapsed);
        self::assertSame(0, $client->getPool()->stats()['created']);
        self::assertTrue($this->runInCoroutine(static fn (): bool => $client->ping()));
    }

    #[Test]
    public function supportsFractionalZaddPairsAndMemberScores(): void
    {
        $client = $this->createClient();
        $zset = $this->key('zset-fractional');

        $result = $this->runInCoroutine(function () use ($client, $zset): array {
            $pairs = $client->zaddPairs($zset, [[1.5, 'one'], [0.25, 'two']]);
            $members = $client->zaddMembers($zset, ['three' => 2.75]);
            $ranges = $client->zrange($zset, 0, -1, true);

            return ['pairs' => $pairs, 'members' => $members, 'ranges' => $ranges];
        });

        self::assertSame(2, $result['pairs']);
        self::assertSame(1, $result['members']);
        self::assertEqualsWithDelta(['two' => 0.25, 'one' => 1.5, 'three' => 2.75], $result['ranges'], 0.0001);
    }
}
