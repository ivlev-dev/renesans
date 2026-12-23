<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\MongoDb\MongoClient;
use Renesans\MongoDb\MongoClientOptions;
use Renesans\MongoDb\Odm\DocumentManager;
use Renesans\Testing\ServiceAvailability;
use Time\Duration;

abstract class MongoIntegrationTestCase extends TestCase
{
    protected MongoClient $client;

    protected DocumentManager $manager;

    protected string $databaseName;

    protected function setUp(): void
    {
        ServiceAvailability::requireMongo($this);
        $this->databaseName = $this->env('MONGO_DATABASE', 'renesans_odm_test');

        $options = new MongoClientOptions(
            host: $this->env('MONGO_HOST', 'mongo'),
            port: (int) $this->env('MONGO_PORT', '27017'),
            username: $this->env('MONGO_USER', 'renesans'),
            password: $this->env('MONGO_PASSWORD', 'renesans'),
            authSource: $this->env('MONGO_AUTH_SOURCE', 'admin'),
            defaultDatabase: $this->databaseName,
            connectTimeout: 2.0,
            requestTimeout: 2.5,
            appName: 'renesans-mongodb-odm-tests',
            tls: false,
        );

        $this->client = new MongoClient($options);

        $this->runInLoop(function (): void {
            $this->client->selectDatabase($this->databaseName)->drop();
        });

        $this->manager = new DocumentManager($this->client, $this->databaseName);
    }

    protected function tearDown(): void
    {
        if (!isset($this->client)) {
            Loop::reset();

            return;
        }

        try {
            $this->runInLoop(function (): void {
                $this->client->selectDatabase($this->databaseName)->drop();
            });
        } catch (\Throwable) {
        } finally {
            try {
                $this->runInLoop(function (): void {
                    $this->client->close();
                });
            } catch (\Throwable) {
            }

            Loop::reset();
        }
    }

    protected function runInLoop(callable $callback, float $timeoutSeconds = 3.0): mixed
    {
        $loop = new EventLoop();
        Loop::set($loop);

        $result = null;
        $error = null;
        $settled = false;

        $coroutine = Coroutine::createOn($loop, function () use ($callback, &$result): void {
            $result = $callback();
        });

        $coroutine->onComplete(function (bool $fulfilled, mixed $value) use (&$error, &$settled): void {
            $settled = true;
            if (!$fulfilled) {
                $error = $value instanceof \Throwable
                    ? $value
                    : new \RuntimeException((string) $value);
            }
        });

        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$settled) {
            $now = hrtime(true);
            if ($now >= $deadline) {
                throw new \RuntimeException('MongoDB operation did not finish within timeout');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        if ($error !== null) {
            throw $error;
        }

        return $result;
    }

    private function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }
}
