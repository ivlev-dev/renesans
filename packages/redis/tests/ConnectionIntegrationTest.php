<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

require_once __DIR__ . '/RedisTestCase.php';
require_once __DIR__ . '/Support/FakeRedisServer.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Future;
use Renesans\Redis\Exception\CommandException;
use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\Exception\CoroutineRequiredException;
use Renesans\Redis\Exception\TimeoutException;
use Renesans\Redis\RedisConnection;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\Tests\Support\FakeRedisServer;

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
    public function subscribeReconnectsAndResubscribesChannelsAndPatternsAfterDrop(): void
    {
        $clientName = 'renesans-redis-sub:' . bin2hex(random_bytes(6));
        $subscriberOptions = $this->redisOptions([
            'client_name' => $clientName,
            'command_timeout' => 2.0,
            'subscribe_reconnect_timeout' => 5.0,
            'subscribe_reconnect_initial_delay' => 0.05,
            'subscribe_reconnect_max_delay' => 0.2,
        ]);
        $publisherOptions = $this->redisOptions();
        $channel = $this->key('reconnect:channel');
        $pattern = $this->key('reconnect:pattern:*');
        $patternChannel = $this->key('reconnect:pattern:one');
        $received = [];

        $subscriber = async(function () use ($subscriberOptions, $channel, $pattern, &$received): void {
            $connection = $this->trackConnection(RedisConnection::connect($subscriberOptions, $this->loop));
            $connection->subscribe(
                [$channel],
                static function (string $receivedChannel, string $message) use (&$received): ?bool {
                    $received[] = [$receivedChannel, $message];

                    return count($received) >= 3 ? false : null;
                },
                [$pattern],
            );
        });

        $controller = async(function () use (
            $publisherOptions,
            $clientName,
            $channel,
            $patternChannel,
            &$received,
        ): void {
            $publisher = $this->trackConnection(RedisConnection::connect($publisherOptions, $this->loop));
            $admin = $this->trackConnection(RedisConnection::connect($publisherOptions, $this->loop));
            $this->publishUntilReceived($publisher, $channel, 'first', 1, $received);
            $clientId = $this->findClientIdByName($admin, $clientName);
            $killed = $admin->command('CLIENT', 'KILL', 'ID', $clientId);
            self::assertSame(1, (int) $killed);
            $this->publishUntilReceived($publisher, $patternChannel, 'second', 2, $received);
            $this->publishUntilReceived($publisher, $channel, 'third', 3, $received);
        });

        $this->awaitFuture(Future::all([$subscriber, $controller]), 8.0);

        self::assertSame(
            [
                [$channel, 'first'],
                [$patternChannel, 'second'],
                [$channel, 'third'],
            ],
            $received,
        );
    }

    #[Test]
    public function subscribeReconnectTimesOutWithBackoffWhenServerUnavailable(): void
    {
        $connectionLog = sys_get_temp_dir() . '/renesans-fake-redis-accept-' . bin2hex(random_bytes(6)) . '.log';
        $fake = new FakeRedisServer([
            'connection_log_file' => $connectionLog,
            'disconnect_after_command' => 'SUBSCRIBE',
            'reject_after_first_connection' => true,
        ]);
        $connection = null;

        try {
            $options = new RedisOptions(
                host: '127.0.0.1',
                port: $fake->port(),
                clientName: 'renesans-redis-timeout',
                connectTimeout: 0.2,
                commandTimeout: 0.5,
                tls: false,
                subscribeReconnectTimeout: 0.4,
                subscribeReconnectInitialDelay: 0.05,
                subscribeReconnectMaxDelay: 0.1,
            );
            $startedAt = hrtime(true);

            try {
                $this->runInCoroutine(function () use ($options, &$connection): void {
                    $connection = $this->trackConnection(RedisConnection::connect($options, $this->loop));
                    $connection->subscribe(['test:unavailable'], static fn (): bool => true);
                }, 5.0);
                self::fail('Expected ConnectionException after reconnect timeout');
            } catch (ConnectionException $error) {
                self::assertStringContainsString('reconnect timed out', strtolower($error->getMessage()));
            }

            $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
            self::assertGreaterThanOrEqual(0.3, $elapsed);
            self::assertLessThan(2.0, $elapsed);
            self::assertInstanceOf(RedisConnection::class, $connection);
            self::assertTrue($connection->isClosed());
            $attempts = is_file($connectionLog)
                ? array_filter(explode("\n", trim((string) file_get_contents($connectionLog))))
                : [];
            self::assertGreaterThanOrEqual(3, count($attempts));
            self::assertLessThanOrEqual(20, count($attempts));
        } finally {
            $fake->stop();

            if (is_file($connectionLog)) {
                @unlink($connectionLog);
            }
        }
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

    /**
     * @param array<int, array{0: string, 1: string}> $received
     */
    private function publishUntilReceived(
        RedisConnection $publisher,
        string $channel,
        string $message,
        int $expected,
        array &$received,
    ): void {
        $delivered = false;
        $deadline = hrtime(true) + 3_000_000_000;

        while (count($received) < $expected) {
            if (hrtime(true) >= $deadline) {
                throw new \RuntimeException('Failed to deliver subscribed message in time');
            }

            if (!$delivered && (int) $publisher->command('PUBLISH', $channel, $message) >= 1) {
                $delivered = true;
            }

            delay(0.01);
        }
    }

    private function findClientIdByName(RedisConnection $connection, string $clientName): int
    {
        $list = $connection->command('CLIENT', 'LIST');

        if (!is_string($list)) {
            throw new \RuntimeException('Unexpected CLIENT LIST reply');
        }

        foreach (explode("\n", trim($list)) as $line) {
            $fields = [];

            foreach (explode(' ', trim($line)) as $field) {
                $parts = explode('=', $field, 2);

                if (count($parts) === 2) {
                    $fields[$parts[0]] = $parts[1];
                }
            }

            if (
                ($fields['name'] ?? null) === $clientName
                && isset($fields['id'])
                && ctype_digit($fields['id'])
            ) {
                return (int) $fields['id'];
            }
        }

        throw new \RuntimeException('Subscriber client was not found in CLIENT LIST');
    }
}
