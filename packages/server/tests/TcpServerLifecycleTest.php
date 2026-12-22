<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Deferred;
use Renesans\EventLoop\Loop;
use Renesans\Server\Exception\ConnectionClosedException;
use Renesans\Server\Exception\ServerAlreadyRunningException;
use Renesans\Server\Exception\ServerException;
use Renesans\Server\ServerOptions;
use Renesans\Server\TcpServer;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/ServerTestCase.php';

final class TcpServerLifecycleTest extends ServerTestCase
{
    #[Test]
    public function startBindsEphemeralPortAndParsesAddress(): void
    {
        $server = $this->createServer();
        $this->assertFalse($server->isRunning());

        $server->start();
        $this->assertTrue($server->isRunning());
        $this->assertSame('127.0.0.1', $server->getHost());
        $this->assertGreaterThan(0, $server->getPort());
        $this->assertStringStartsWith('127.0.0.1:', $server->getAddress());
        $this->assertSame(0, $server->getConnectionCount());

        $server->stop();
        $this->assertFalse($server->isRunning());
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function addressAccessorsBeforeStartThrow(): void
    {
        $server = $this->createServer();

        foreach (['getAddress', 'getHost', 'getPort'] as $method) {
            try {
                $server->{$method}();
                $this->fail('Expected exception for ' . $method);
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function addressFormatsAreSupported(): void
    {
        foreach (['127.0.0.1:0', 'tcp://127.0.0.1:0', 'localhost:0', '[::1]:0'] as $address) {
            $server = $this->createServer($address);
            $server->start();
            $this->assertTrue($server->isRunning());
            $this->assertGreaterThan(0, $server->getPort());
            $this->assertNotSame('', $server->getHost());
            $server->stop();
            $this->assertFalse($server->isRunning());
        }
    }

    #[Test]
    public function emptyOrUnsupportedAddressIsRejected(): void
    {
        foreach (['', '   ', 'http://127.0.0.1:80', '127.0.0.1'] as $address) {
            try {
                new TcpServer($address, null, $this->loop);
                $this->fail('Expected InvalidArgumentException for ' . $address);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function doubleStartThrows(): void
    {
        $server = $this->createServer();
        $server->start();

        try {
            $server->start();
            $this->fail('Expected ServerAlreadyRunningException');
        } catch (ServerAlreadyRunningException) {
            $this->addToAssertionCount(1);
        }

        $server->stop();
    }

    #[Test]
    public function bindFailureThrowsServerException(): void
    {
        $first = $this->createServer();
        $first->start();

        $second = $this->createServer($first->getHost() . ':' . $first->getPort());

        try {
            $second->start();
            $this->fail('Expected ServerException');
        } catch (ServerException $error) {
            $this->assertNotSame('', $error->getMessage());
        }

        $first->stop();
    }

    #[Test]
    public function restartAfterStopWorks(): void
    {
        $server = $this->createServer();
        $this->attachEchoHandler($server);

        $server->start();
        $firstPort = $server->getPort();
        $driver = async(function () use ($server): string {
            $client = $this->connect($server->getAddress());
            $this->clientWriteAll($client, 'hello');
            $result = $this->clientReadExactly($client, 5);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $result;
        });
        $this->assertSame('hello', $this->awaitFuture($driver));

        $this->assertFalse($server->isRunning());
        $this->assertTrue($this->loop->isIdle());

        $server->start();
        $this->assertTrue($server->isRunning());
        $this->assertGreaterThan(0, $server->getPort());

        $driver = async(function () use ($server): string {
            $client = $this->connect($server->getAddress());
            $this->clientWriteAll($client, 'again');
            $result = $this->clientReadExactly($client, 5);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $result;
        });
        $this->assertSame('again', $this->awaitFuture($driver));
        $this->assertTrue($this->loop->isIdle());

        $this->assertGreaterThan(0, $firstPort);
    }

    #[Test]
    public function stopClosesListenerAndRefusesNewConnections(): void
    {
        $server = $this->createServer();
        $server->start();
        $address = $server->getAddress();
        $server->stop();

        $errno = 0;
        $errstr = '';
        $client = @\stream_socket_client('tcp://' . $address, $errno, $errstr, 0.2);
        $this->assertFalse($client);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function reusePortOptionWorks(): void
    {
        $options = new ServerOptions(reusePort: true);
        $server = $this->createServer('127.0.0.1:0', $options);
        $server->start();
        $this->assertTrue($server->isRunning());
        $server->stop();
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function serveStartsAndRunsLoopUntilStopped(): void
    {
        $server = $this->createServer();
        $this->attachEchoHandler($server);
        $result = null;

        $driver = async(function () use ($server, &$result): void {
            $client = $this->connect($server->getAddress());
            $this->clientWriteAll($client, 'served');
            $result = $this->clientReadExactly($client, 6);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);
        });

        $server->serve();

        $this->assertSame('served', $result);
        $this->assertFalse($server->isRunning());
        $this->assertTrue($this->loop->isIdle());
        $this->assertTrue($driver->isSettled());
    }

    #[Test]
    public function stopWaitsForActiveConnectionsInsideCoroutine(): void
    {
        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            $line = $connection->readLine();
            delay(0.05);
            $connection->write((string) $line);
        });
        $server->start();

        $driver = async(function () use ($server): array {
            $client = $this->connect($server->getAddress());
            $this->clientWriteAll($client, "slow\n");
            delay(0.01);
            $started = \hrtime(true);
            $server->stop(1.0);
            $elapsed = (\hrtime(true) - $started) / 1_000_000_000;
            $reply = $this->clientReadExactly($client, 5);
            \fclose($client);

            return [$reply, $elapsed];
        });

        [$reply, $elapsed] = $this->awaitFuture($driver);

        $this->assertSame("slow\n", $reply);
        $this->assertGreaterThanOrEqual(0.03, $elapsed);
        $this->assertFalse($server->isRunning());
        $this->assertSame(0, $server->getConnectionCount());
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function stopTimeoutForceClosesConnections(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            while ($connection->read() !== '') {
            }
        });
        $server->start();

        $driver = async(function () use ($server): array {
            $client = $this->connect($server->getAddress());
            delay(0.01);
            $started = \hrtime(true);
            $server->stop(0.05);
            $elapsed = (\hrtime(true) - $started) / 1_000_000_000;
            \fclose($client);

            return [$elapsed, $server->getConnectionCount()];
        });

        [$elapsed, $count] = $this->awaitFuture($driver);

        $this->assertGreaterThanOrEqual(0.04, $elapsed);
        $this->assertLessThan(1.0, $elapsed);
        $this->assertSame(0, $count);
        $this->assertFalse($server->isRunning());
        $this->drainLoop();
        $this->assertTrue($this->loop->isIdle());
        $this->assertNotEmpty($errors);
        $this->assertInstanceOf(ConnectionClosedException::class, $errors[0]);
    }

    #[Test]
    public function stopOutsideCoroutineWithoutTimeoutClosesImmediately(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            while ($connection->read() !== '') {
            }
        });
        $server->start();

        $client = $this->connect($server->getAddress());
        $this->clientWriteAll($client, 'x');
        $this->waitFor(static fn (): bool => $server->getConnectionCount() === 1);

        $server->stop(null);

        $this->assertFalse($server->isRunning());
        $this->assertSame(0, $server->getConnectionCount());
        $this->drainLoop();
        $this->assertTrue($this->loop->isIdle());
        $this->assertNotEmpty($errors);
    }

    #[Test]
    public function stopOutsideCoroutineWithTimeoutForceClosesLater(): void
    {
        $this->loop->setErrorHandler(static function (\Throwable $error): void {
        });

        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            while ($connection->read() !== '') {
            }
        });
        $server->start();

        $client = $this->connect($server->getAddress());
        $this->clientWriteAll($client, 'x');
        $this->waitFor(static fn (): bool => $server->getConnectionCount() === 1);

        $server->stop(0.03);

        $this->assertFalse($server->isRunning());
        $this->assertSame(1, $server->getConnectionCount());

        $this->drainLoop(1.0);
        $this->assertSame(0, $server->getConnectionCount());
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function stopCancelsPendingForceCloseTimerWhenConnectionsFinish(): void
    {
        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            while ($connection->read() !== '') {
            }
        });
        $server->start();

        $client = $this->connect($server->getAddress());
        $this->clientWriteAll($client, 'x');
        $this->waitFor(static fn (): bool => $server->getConnectionCount() === 1);

        $server->stop(5.0);
        $connectionsBeforeClose = $server->getConnectionCount();
        $this->assertSame(1, $connectionsBeforeClose);

        \fclose($client);
        $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0, 1.0);

        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function handlerExceptionDoesNotBreakOtherConnections(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $server = $this->createServer();
        $server->onConnection(function ($connection): void {
            $data = $connection->read();

            if ($data === 'boom') {
                throw new \RuntimeException('handler failure');
            }

            $connection->write($data);
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $bad = $this->connect($server->getAddress());
            $good = $this->connect($server->getAddress());
            $this->clientWriteAll($bad, 'boom');
            $this->clientWriteAll($good, 'ok');
            $result = $this->clientReadExactly($good, 2);
            \fclose($bad);
            \fclose($good);
            delay(0.01);
            $server->stop(0.5);

            return $result;
        });

        $this->assertSame('ok', $this->awaitFuture($driver));
        $this->assertNotEmpty($errors);
        $this->assertSame('handler failure', $errors[0]->getMessage());
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function multipleHandlersRunSequentially(): void
    {
        $order = [];
        $server = $this->createServer();
        $server->onConnection(function ($connection) use (&$order): void {
            $order[] = 'first:' . $connection->readExactly(1);
            $connection->write('a');
        });
        $server->onConnection(function ($connection) use (&$order): void {
            $order[] = 'second:' . $connection->readExactly(1);
            $connection->write('b');
        });
        $server->start();

        $driver = async(function () use ($server): array {
            $client = $this->connect($server->getAddress());
            $this->clientWriteAll($client, 'xy');
            $first = $this->clientReadExactly($client, 1);
            $this->clientWriteAll($client, 'z');
            $second = $this->clientReadExactly($client, 1);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return [$first, $second];
        });

        $this->assertSame(['a', 'b'], $this->awaitFuture($driver));
        $this->assertSame(['first:x', 'second:y'], $order);
    }

    #[Test]
    public function stopIsIdempotentAndStopsHandlersOnClosedConnection(): void
    {
        $server = $this->createServer();
        $server->start();
        $server->stop();
        $server->stop();
        $server->stop(1.0);

        $this->assertFalse($server->isRunning());
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function deferredCompletionFromHandlerIsObserved(): void
    {
        $server = $this->createServer();
        $done = new Deferred($this->loop);
        $server->onConnection(static function ($connection) use ($done): void {
            $connection->write('done');
            $done->resolve($connection->getId());
        });
        $server->start();

        $driver = async(function () use ($server, $done): array {
            $client = $this->connect($server->getAddress());
            $reply = $this->clientReadExactly($client, 4);
            $id = await($done->getFuture());
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return [$reply, $id];
        });

        [$reply, $id] = $this->awaitFuture($driver);
        $this->assertSame('done', $reply);
        $this->assertGreaterThan(0, $id);
        $this->assertTrue($this->loop->isIdle());
    }

    private function attachEchoHandler(TcpServer $server): void
    {
        $server->onConnection(static function ($connection): void {
            $data = $connection->read();

            if ($data !== '') {
                $connection->write($data);
            }
        });
    }
}
