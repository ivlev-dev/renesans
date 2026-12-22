<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\MongoDb\MongoClient;
use Renesans\MongoDb\MongoClientOptions;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

abstract class MongoTestCase extends TestCase
{
    private static ?bool $mongoAvailable = null;

    protected EventLoop $loop;

    /** @var list<MongoClient> */
    protected array $clients = [];

    protected string $database = 'renesans_test';

    protected function setUp(): void
    {
        if (!self::isMongoAvailable()) {
            $this->markTestSkipped('MongoDB server is not available');
        }

        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $this->clients = [];
        $this->database = self::env('MONGO_DATABASE', 'renesans_test');
        $client = $this->createClient();
        $database = $this->database;
        $this->runCoroutine(static fn (): array => $client->command($database, ['dropDatabase' => 1]));
    }

    protected function tearDown(): void
    {
        if (!isset($this->loop)) {
            return;
        }

        $database = $this->database;

        foreach ($this->clients as $client) {
            try {
                if ($client->isConnected()) {
                    $this->runCoroutine(
                        static fn (): array => $client->command($database, ['dropDatabase' => 1]),
                        3.0,
                    );
                }
            } catch (\Throwable) {
            }

            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];
        Loop::reset();
    }

    protected function createClient(): MongoClient
    {
        $client = new MongoClient(new MongoClientOptions(
            host: self::env('MONGO_HOST', 'mongo'),
            port: (int) self::env('MONGO_PORT', '27017'),
            username: self::env('MONGO_USER', 'renesans'),
            password: self::env('MONGO_PASSWORD', 'renesans'),
            authSource: self::env('MONGO_AUTH_SOURCE', 'admin'),
            defaultDatabase: $this->database,
            connectTimeout: 3.0,
            requestTimeout: 3.0,
            appName: 'renesans-mongodb-tests',
            tls: false,
        ), $this->loop);

        $this->clients[] = $client;

        return $client;
    }

    protected function runCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        $future = async($callback);
        $this->waitFor([$future], $timeout);

        return await($future);
    }

    /**
     * @param list<Future<mixed>> $futures
     * @return list<mixed>
     */
    protected function awaitFutures(array $futures, float $timeout = 5.0): array
    {
        $this->waitFor($futures, $timeout);

        $results = [];

        foreach ($futures as $future) {
            $results[] = await($future);
        }

        return $results;
    }

    /**
     * @param list<Future<mixed>> $futures
     */
    protected function waitFor(array $futures, float $timeout): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (true) {
            $pending = false;

            foreach ($futures as $future) {
                if (!$future->isSettled()) {
                    $pending = true;
                    break;
                }
            }

            if (!$pending) {
                return;
            }

            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('MongoDB operation did not complete in time');
            }

            $remaining = \min(20_000_000, \max(1, $deadline - $now));
            $this->loop->runOnce(Duration::fromNanoseconds($remaining));
        }
    }

    protected static function env(string $name, string $default): string
    {
        $value = \getenv($name);

        if ($value === false || $value === '') {
            return $default;
        }

        return $value;
    }

    private static function isMongoAvailable(): bool
    {
        if (self::$mongoAvailable !== null) {
            return self::$mongoAvailable;
        }

        $host = self::env('MONGO_HOST', 'mongo');
        $port = (int) self::env('MONGO_PORT', '27017');
        $address = \sprintf('tcp://%s:%d', \str_contains($host, ':') ? '[' . $host . ']' : $host, $port);
        $stream = @\stream_socket_client($address, $errno, $errstr, 0.25);

        if ($stream === false) {
            self::$mongoAvailable = false;

            return false;
        }

        @\fclose($stream);
        self::$mongoAvailable = true;

        return true;
    }
}
