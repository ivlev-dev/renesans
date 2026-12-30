<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Deferred;
use Renesans\Server\Exception\LimitExceededException;
use Renesans\Server\Exception\TimeoutException;
use Renesans\Server\ServerOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/ServerTestCase.php';

final class ServerLimitsTest extends ServerTestCase
{
    #[Test]
    public function maxConnectionsRejectsExcessConnectionsAndKeepsActiveOne(): void
    {
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(maxConnections: 1));
        $server->onConnection(static function ($connection): void {
            while (true) {
                $data = $connection->read();

                if ($data === '') {
                    break;
                }

                $connection->write('echo:' . $data);
            }
        });
        $server->start();

        $driver = async(function () use ($server): array {
            $first = $this->connect($server->getAddress());
            delay(0.02);
            $this->clientWriteAll($first, 'x');
            $reply = $this->clientReadExactly($first, 6);
            $second = $this->connect($server->getAddress());
            $rejected = $this->clientReadAll($second);
            \fclose($first);
            \fclose($second);
            delay(0.02);
            $count = $server->getConnectionCount();
            $server->stop(0.5);

            return [$reply, $rejected, $count];
        });

        [$reply, $rejected, $count] = $this->awaitFuture($driver);

        $this->assertSame('echo:x', $reply);
        $this->assertSame('', $rejected);
        $this->assertSame(0, $count);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function idleTimeoutClosesIdleConnection(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $server = $this->createServer('127.0.0.1:0', new ServerOptions(readTimeout: 0.0, idleTimeout: 0.05));
        $server->onConnection(static function ($connection): void {
            $connection->read();
        });
        $server->start();

        $driver = async(function () use ($server): int {
            $client = $this->connect($server->getAddress());
            delay(0.12);
            $count = $server->getConnectionCount();
            $server->stop(0.5);
            \fclose($client);

            return $count;
        });

        $this->assertSame(0, $this->awaitFuture($driver));
        $this->assertNotEmpty($errors);
        $this->assertInstanceOf(TimeoutException::class, $errors[0]);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readTimeoutTakesPrecedenceOverIdleTimeout(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $server = $this->createServer('127.0.0.1:0', new ServerOptions(readTimeout: 0.04, idleTimeout: 1.0));
        $server->onConnection(static function ($connection): void {
            $connection->read();
        });
        $server->start();

        $driver = async(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            delay(0.1);
            $server->stop(0.5);
            \fclose($client);
        });

        $this->awaitFuture($driver);

        $this->assertNotEmpty($errors);
        $this->assertInstanceOf(TimeoutException::class, $errors[0]);
        $this->assertSame(0, $server->getConnectionCount());
    }
    #[Test]
    public function zeroReadTimeoutWithIdleFallbackClosesIdleConnection(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $server = $this->createServer('127.0.0.1:0', new ServerOptions(readTimeout: 0.0, idleTimeout: 0.05));
        $server->onConnection(static function ($connection): void {
            $connection->read();
        });
        $server->start();

        $driver = async(function () use ($server): int {
            $client = $this->connect($server->getAddress());
            delay(0.12);
            $count = $server->getConnectionCount();
            $server->stop(0.5);
            \fclose($client);

            return $count;
        });

        $this->assertSame(0, $this->awaitFuture($driver));
        $this->assertNotEmpty($errors);
        $this->assertInstanceOf(TimeoutException::class, $errors[0]);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readBufferOverflowReleasesServerSlot(): void
    {
        $error = null;
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$error, $done): void {
            try {
                $connection->readExactly(1_048_577, 1.0);
            } catch (\Throwable $exception) {
                $error = $exception;
            }

            $done->resolve(null);
        });
        $server->start();

        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            $this->clientWriteAll($client, \str_repeat('x', 1_048_577));
            await($done->getFuture());
            delay(0.01);
            \fclose($client);
            $server->stop(0.5);
        });

        $this->awaitFuture($driver, 2.0);

        $this->assertInstanceOf(LimitExceededException::class, $error);
        $this->assertSame(0, $server->getConnectionCount());
        $this->assertTrue($this->loop->isIdle());
    }

}
