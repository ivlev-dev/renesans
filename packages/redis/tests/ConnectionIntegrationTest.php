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
use Renesans\Redis\RedisConnection;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class ConnectionIntegrationTest extends RedisTestCase
{
    #[Test]
    public function connectRequiresCoroutine(): void
    {
        $this->expectException(CoroutineRequiredException::class);
        RedisConnection::connect($this->redisOptions());
    }

    #[Test]
    public function connectsWithResp3AndAnswersPing(): void
    {
        $result = $this->runInCoroutine(function (): array {
            $connection = $this->trackConnection(RedisConnection::connect($this->redisOptions(), $this->loop));
            $hello = $connection->command('HELLO');

            return [
                'ping' => $connection->command('PING'),
                'hello' => $hello,
            ];
        });

        self::assertSame('PONG', $result['ping']);
        self::assertIsArray($result['hello']);
        self::assertSame(3, $result['hello']['proto'] ?? null);
    }

    #[Test]
    public function setsGetsAndDeletesBinaryValues(): void
    {
        $key = $this->key('binary');
        $binary = "\x00\x01\r\n\xffbinary\xfe";

        $result = $this->runInCoroutine(function () use ($key, $binary): array {
            $connection = $this->trackConnection(RedisConnection::connect($this->redisOptions(), $this->loop));

            return [
                'set' => $connection->command('SET', $key, $binary),
                'get' => $connection->command('GET', $key),
                'exists' => $connection->command('EXISTS', $key),
                'del' => $connection->command('DEL', $key),
                'existsAfter' => $connection->command('EXISTS', $key),
                'missing' => $connection->command('GET', $key),
            ];
        });

        self::assertSame('OK', $result['set']);
        self::assertSame($binary, $result['get']);
        self::assertSame(1, $result['exists']);
        self::assertSame(1, $result['del']);
        self::assertSame(0, $result['existsAfter']);
        self::assertNull($result['missing']);
    }

    #[Test]
    public function throwsCommandExceptionForRedisErrors(): void
    {
        $key = $this->key('wrongtype');

        $this->runInCoroutine(function () use ($key): void {
            $connection = $this->trackConnection(RedisConnection::connect($this->redisOptions(), $this->loop));
            $connection->command('SET', $key, 'string');

            try {
                $connection->command('LPUSH', $key, 'value');
                self::fail('Expected CommandException for WRONGTYPE');
            } catch (CommandException $error) {
                self::assertSame('WRONGTYPE', $error->errorType);
            }

            try {
                $connection->command('NOSUCHCOMMAND_XYZ');
                self::fail('Expected CommandException for unknown command');
            } catch (CommandException $error) {
                self::assertSame('ERR', $error->errorType);
                self::assertStringContainsString('unknown command', strtolower($error->getMessage()));
            }

            self::assertSame('PONG', $connection->command('PING'));
            $connection->close();
            self::assertTrue($connection->isClosed());
        });
    }

    #[Test]
    public function closedConnectionThrowsConnectionException(): void
    {
        $this->expectException(ConnectionException::class);

        $this->runInCoroutine(function (): void {
            $connection = $this->trackConnection(RedisConnection::connect($this->redisOptions(), $this->loop));
            $connection->close();
            $connection->command('PING');
        });
    }

    #[Test]
    public function pipelineReturnsResultsAndErrors(): void
    {
        $first = $this->key('pipe:one');
        $second = $this->key('pipe:two');

        $results = $this->runInCoroutine(function () use ($first, $second): array {
            $connection = $this->trackConnection(RedisConnection::connect($this->redisOptions(), $this->loop));

            return $connection->pipeline([
                ['SET', $first, 'value'],
                ['NOSUCHCOMMAND_XYZ'],
                ['GET', $first],
                ['INCR', $second],
                ['INCR', $second],
            ]);
        });

        self::assertCount(5, $results);
        self::assertSame('OK', $results[0]);
        self::assertInstanceOf(CommandException::class, $results[1]);
        self::assertStringContainsString('unknown command', strtolower($results[1]->getMessage()));
        self::assertSame('value', $results[2]);
        self::assertSame(1, $results[3]);
        self::assertSame(2, $results[4]);
    }

    #[Test]
    public function pipelineRejectsMalformedCommands(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->runInCoroutine(function (): void {
            $connection = $this->trackConnection(RedisConnection::connect($this->redisOptions(), $this->loop));
            $connection->pipeline([[]]);
        });
    }

    #[Test]
    public function multiExecutesQueuedCommandsAndReturnsErrorsInResults(): void
    {
        $key = $this->key('multi');

        $results = $this->runInCoroutine(function () use ($key): array {
            $connection = $this->trackConnection(RedisConnection::connect($this->redisOptions(), $this->loop));

            return $connection->multi(static function ($transaction) use ($key): void {
                $transaction->queue('SET', $key, '1');
                $transaction->queue('INCR', $key);
                $transaction->queue('LPUSH', $key, 'oops');
                $transaction->queue('GET', $key);
            });
        });

        self::assertCount(4, $results);
        self::assertSame('OK', $results[0]);
        self::assertSame(2, $results[1]);
        self::assertInstanceOf(CommandException::class, $results[2]);
        self::assertSame('WRONGTYPE', $results[2]->errorType);
        self::assertSame('2', $results[3]);
    }

    #[Test]
    public function multiDiscardsTransactionWhenCallbackThrows(): void
    {
        $key = $this->key('multi:discard');

        $this->runInCoroutine(function () use ($key): void {
            $connection = $this->trackConnection(RedisConnection::connect($this->redisOptions(), $this->loop));

            try {
                $connection->multi(static function ($transaction) use ($key): void {
                    $transaction->queue('SET', $key, 'should-not-exist');
                    throw new \RuntimeException('abort transaction');
                });
                self::fail('Expected callback exception to propagate');
            } catch (\RuntimeException $error) {
                self::assertSame('abort transaction', $error->getMessage());
            }

            self::assertNull($connection->command('GET', $key));
            self::assertSame('PONG', $connection->command('PING'));
        });
    }

    #[Test]
    public function subscribeReceivesPublishedMessagesAndStopsOnFalse(): void
    {
        $subscriberOptions = $this->redisOptions(['command_timeout' => 2.0]);
        $publisherOptions = $this->redisOptions();
        $channel = $this->key('channel');
        $received = [];

        $subscriber = async(function () use ($subscriberOptions, $channel, &$received): void {
            $connection = RedisConnection::connect($subscriberOptions, $this->loop);
            $this->trackConnection($connection);

            $connection->subscribe([$channel], static function (string $receivedChannel, string $message) use (&$received): ?bool {
                $received[] = [$receivedChannel, $message];

                return count($received) >= 2 ? false : null;
            });
        });

        $publisher = async(function () use ($publisherOptions, $channel): void {
            $connection = RedisConnection::connect($publisherOptions, $this->loop);
            $this->trackConnection($connection);
            $deadline = hrtime(true) + 3_000_000_000;
            $published = 0;

            while ($published < 2) {
                if (hrtime(true) >= $deadline) {
                    throw new \RuntimeException('Failed to publish to subscriber in time');
                }

                $message = $published === 0 ? 'first' : 'second';

                if ($connection->command('PUBLISH', $channel, $message) >= 1) {
                    $published++;
                    continue;
                }

                delay(0.01);
            }
        });

        $this->awaitFuture(Future::all([$subscriber, $publisher]), 5.0);

        self::assertSame([[$channel, 'first'], [$channel, 'second']], $received);
    }

    #[Test]
    public function subscribeSurvivesIdleLongerThanCommandTimeout(): void
    {
        $subscriberOptions = $this->redisOptions(['command_timeout' => 0.3]);
        $publisherOptions = $this->redisOptions();
        $channel = $this->key('channel:idle');
        $received = [];

        $subscriber = async(function () use ($subscriberOptions, $channel, &$received): void {
            $connection = $this->trackConnection(RedisConnection::connect($subscriberOptions, $this->loop));
            $connection->subscribe([$channel], static function (string $receivedChannel, string $message) use (&$received): bool {
                $received[] = [$receivedChannel, $message];

                return false;
            });
            self::assertFalse($connection->isClosed());
        });

        $publisher = async(function () use ($publisherOptions, $channel): void {
            delay(0.8);
            $connection = $this->trackConnection(RedisConnection::connect($publisherOptions, $this->loop));
            $deadline = hrtime(true) + 3_000_000_000;

            while (true) {
                if (hrtime(true) >= $deadline) {
                    throw new \RuntimeException('Failed to publish to subscriber in time');
                }

                if ($connection->command('PUBLISH', $channel, 'after-idle') >= 1) {
                    return;
                }

                delay(0.01);
            }
        });

        $this->awaitFuture(Future::all([$subscriber, $publisher]), 5.0);

        self::assertSame([[$channel, 'after-idle']], $received);
    }

    #[Test]
    public function commandTimeoutThrowsTimeoutExceptionAndClosesConnection(): void
    {
        $options = $this->redisOptions(['command_timeout' => 0.3]);

        $connection = $this->runInCoroutine(
            fn (): RedisConnection => $this->trackConnection(RedisConnection::connect($options, $this->loop)),
        );

        $startedAt = hrtime(true);

        try {
            $this->runInCoroutine(fn (): mixed => $connection->command('BLPOP', $this->key('never'), 5));
            self::fail('Expected TimeoutException');
        } catch (TimeoutException $error) {
            self::assertStringContainsString('timed out', strtolower($error->getMessage()));
        }

        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
        self::assertGreaterThanOrEqual(0.2, $elapsed);
        self::assertLessThan(2.0, $elapsed);
        self::assertTrue($connection->isClosed());
    }
}
