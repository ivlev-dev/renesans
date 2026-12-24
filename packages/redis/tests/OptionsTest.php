<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

require_once __DIR__ . '/RedisTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;

final class OptionsTest extends RedisTestCase
{
    protected bool $requiresRedis = false;

    #[Test]
    public function redisOptionsExposeDefaults(): void
    {
        $options = new RedisOptions();

        self::assertSame('127.0.0.1', $options->host);
        self::assertSame(6379, $options->port);
        self::assertNull($options->password);
        self::assertNull($options->username);
        self::assertSame(0, $options->database);
        self::assertSame(5.0, $options->connectTimeout);
        self::assertSame(30.0, $options->commandTimeout);
        self::assertSame('renesans-redis', $options->clientName);
        self::assertSame(64 * 1024 * 1024, $options->maxResponseBytes);
        self::assertSame(30.0, $options->subscribeReconnectTimeout);
        self::assertSame(0.1, $options->subscribeReconnectInitialDelay);
        self::assertSame(2.0, $options->subscribeReconnectMaxDelay);
    }

    #[Test]
    public function redisOptionsFromArrayMapsKeysAndIgnoresUnknown(): void
    {
        $options = RedisOptions::fromArray([
            'host' => 'redis',
            'port' => '6380',
            'password' => 'secret',
            'username' => 'admin',
            'database' => '3',
            'connect_timeout' => '1.5',
            'command_timeout' => 2,
            'subscribe_reconnect_timeout' => '4.5',
            'subscribe_reconnect_initial_delay' => '0.25',
            'subscribe_reconnect_max_delay' => '1.5',
            'client_name' => 'app',
            'max_response_bytes' => 1048576,
            'unknown_option' => 'ignored',
        ]);

        self::assertSame('redis', $options->host);
        self::assertSame(6380, $options->port);
        self::assertSame('secret', $options->password);
        self::assertSame('admin', $options->username);
        self::assertSame(3, $options->database);
        self::assertSame(1.5, $options->connectTimeout);
        self::assertSame(2.0, $options->commandTimeout);
        self::assertSame(4.5, $options->subscribeReconnectTimeout);
        self::assertSame(0.25, $options->subscribeReconnectInitialDelay);
        self::assertSame(1.5, $options->subscribeReconnectMaxDelay);
        self::assertSame('app', $options->clientName);
        self::assertSame(1048576, $options->maxResponseBytes);
    }

    #[Test]
    public function redisOptionsFromArrayConvertsEmptyPasswordToNull(): void
    {
        $options = RedisOptions::fromArray(['password' => '', 'username' => '']);

        self::assertNull($options->password);
        self::assertNull($options->username);
    }

    #[Test]
    public function rejectsInvalidRedisOptions(): void
    {
        $cases = [
            static fn (): RedisOptions => new RedisOptions(host: ''),
            static fn (): RedisOptions => new RedisOptions(port: 0),
            static fn (): RedisOptions => new RedisOptions(port: 65536),
            static fn (): RedisOptions => new RedisOptions(database: -1),
            static fn (): RedisOptions => new RedisOptions(connectTimeout: 0.0),
            static fn (): RedisOptions => new RedisOptions(connectTimeout: -1.0),
            static fn (): RedisOptions => new RedisOptions(connectTimeout: INF),
            static fn (): RedisOptions => new RedisOptions(commandTimeout: 0.0),
            static fn (): RedisOptions => new RedisOptions(commandTimeout: NAN),
            static fn (): RedisOptions => new RedisOptions(subscribeReconnectTimeout: 0.0),
            static fn (): RedisOptions => new RedisOptions(subscribeReconnectInitialDelay: 0.0),
            static fn (): RedisOptions => new RedisOptions(subscribeReconnectMaxDelay: INF),
            static fn (): RedisOptions => new RedisOptions(
                subscribeReconnectInitialDelay: 1.0,
                subscribeReconnectMaxDelay: 0.5,
            ),
            static fn (): RedisOptions => new RedisOptions(clientName: ''),
            static fn (): RedisOptions => new RedisOptions(maxResponseBytes: 0),
            static fn (): RedisOptions => new RedisOptions(maxResponseBytes: -1),
            static fn (): RedisOptions => RedisOptions::fromArray(['port' => 'nope']),
            static fn (): RedisOptions => RedisOptions::fromArray(['connect_timeout' => 'abc']),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected invalid Redis options to be rejected');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function poolOptionsExposeDefaultsAndValidate(): void
    {
        $options = new RedisPoolOptions();

        self::assertSame(10, $options->maxConnections);
        self::assertSame(0, $options->minConnections);
        self::assertSame(10, $options->maxIdle);
        self::assertSame(60.0, $options->idleTimeout);
        self::assertSame(5.0, $options->acquireTimeout);

        self::assertSame(0.0, (new RedisPoolOptions(idleTimeout: 0.0))->idleTimeout);

        $cases = [
            static fn (): RedisPoolOptions => new RedisPoolOptions(maxConnections: 0),
            static fn (): RedisPoolOptions => new RedisPoolOptions(minConnections: -1),
            static fn (): RedisPoolOptions => new RedisPoolOptions(maxConnections: 2, minConnections: 3),
            static fn (): RedisPoolOptions => new RedisPoolOptions(maxIdle: -1),
            static fn (): RedisPoolOptions => new RedisPoolOptions(idleTimeout: -1.0),
            static fn (): RedisPoolOptions => new RedisPoolOptions(idleTimeout: INF),
            static fn (): RedisPoolOptions => new RedisPoolOptions(acquireTimeout: 0.0),
            static fn (): RedisPoolOptions => new RedisPoolOptions(acquireTimeout: NAN),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected invalid pool options to be rejected');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
