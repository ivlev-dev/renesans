<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Deferred;
use Renesans\Server\Connection;
use Renesans\Server\Exception\ConnectionClosedException;
use Renesans\Server\ServerOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/ServerTestCase.php';

final class ConnectionCloseTest extends ServerTestCase
{
    #[Test]
    public function closeWhileAnotherCoroutineReadsWakesWithClosedException(): void
    {
        $error = null;
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$error, $done): void {
            $reader = async(static fn () => $connection->read());
            delay(0.01);
            $connection->close();
            $connection->close();

            try {
                await($reader);
            } catch (\Throwable $exception) {
                $error = $exception;
            }

            $done->resolve(null);
        });
        $server->start();

        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            await($done->getFuture());
            \fclose($client);
            $server->stop(0.5);
        });
        $this->awaitFuture($driver);

        $this->assertInstanceOf(ConnectionClosedException::class, $error);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function closeInHandlerSendsWrittenDataAndRejectsFurtherOperations(): void
    {
        $errors = [];
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$errors, $done): void {
            $connection->write('bye');
            $connection->close();
            $connection->close();

            try {
                $connection->write('more');
            } catch (ConnectionClosedException) {
                $errors[] = 'write';
            }

            try {
                $connection->read();
            } catch (ConnectionClosedException) {
                $errors[] = 'read';
            }

            try {
                $connection->readLine();
            } catch (ConnectionClosedException) {
                $errors[] = 'readLine';
            }

            try {
                $connection->readExactly(1);
            } catch (ConnectionClosedException) {
                $errors[] = 'readExactly';
            }

            $errors[] = $connection->isClosed() ? 'closed' : 'open';
            $done->resolve(null);
        });
        $server->start();

        $driver = async(function () use ($server, $done): string {
            $client = $this->connect($server->getAddress());
            $reply = $this->clientReadExactly($client, 3);
            $tail = $this->clientReadAll($client);
            await($done->getFuture());
            \fclose($client);
            $server->stop(0.5);

            return $reply . '|' . $tail;
        });

        $this->assertSame('bye|', $this->awaitFuture($driver));
        $this->assertSame(['write', 'read', 'readLine', 'readExactly', 'closed'], $errors);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function closeDuringPendingWriteWakesWriter(): void
    {
        [$serverStream, $clientStream] = $this->createTcpPair();
        $connection = new Connection(1, $serverStream, 'local', 'local', new ServerOptions(), $this->loop);

        try {
            $driver = async(function () use ($connection): array {
                $error = null;
                $writer = async(static fn () => $connection->write(\str_repeat('w', 8 * 1024 * 1024)));
                delay(0.02);
                $started = \hrtime(true);
                $connection->close();

                try {
                    await($writer);
                } catch (\Throwable $exception) {
                    $error = $exception;
                }

                return [$error, (\hrtime(true) - $started) / 1_000_000_000];
            });

            [$error, $elapsed] = $this->awaitFuture($driver);

            $this->assertInstanceOf(ConnectionClosedException::class, $error);
            $this->assertLessThan(1.0, $elapsed);
            $this->assertTrue($connection->isClosed());
            $this->assertTrue($this->loop->isIdle());
        } finally {
            $connection->close();

            if (\is_resource($clientStream)) {
                \fclose($clientStream);
            }
        }
    }

    #[Test]
    public function closeDuringPendingReadWakesReader(): void
    {
        [$serverStream, $clientStream] = $this->createTcpPair();
        $connection = new Connection(2, $serverStream, 'local', 'local', new ServerOptions(), $this->loop);

        try {
            $driver = async(function () use ($connection): array {
                $error = null;
                $reader = async(static fn () => $connection->read());
                delay(0.01);
                $connection->close();

                try {
                    await($reader);
                } catch (\Throwable $exception) {
                    $error = $exception;
                }

                return [$error, $connection->isClosed()];
            });

            [$error, $closed] = $this->awaitFuture($driver);

            $this->assertInstanceOf(ConnectionClosedException::class, $error);
            $this->assertTrue($closed);
            $this->assertTrue($this->loop->isIdle());
        } finally {
            $connection->close();

            if (\is_resource($clientStream)) {
                \fclose($clientStream);
            }
        }
    }

    #[Test]
    public function peerEofMakesReadsReturnEmptyAndWriteStillWorks(): void
    {
        [$serverStream, $clientStream] = $this->createTcpPair();
        $connection = new Connection(3, $serverStream, 'local', 'local', new ServerOptions(), $this->loop);

        try {
            $driver = async(function () use ($connection, $clientStream): array {
                \stream_socket_shutdown($clientStream, \STREAM_SHUT_WR);
                $first = $connection->read(0, 1.0);
                $eof = $connection->isReadEof();
                $second = $connection->read(0, 1.0);
                $connection->write('back', 1.0);
                $reply = $this->clientReadExactly($clientStream, 4);

                return [$first, $eof, $second, $reply];
            });

            [$first, $eof, $second, $reply] = $this->awaitFuture($driver);

            $this->assertSame('', $first);
            $this->assertTrue($eof);
            $this->assertSame('', $second);
            $this->assertSame('back', $reply);
            $this->assertTrue($this->loop->isIdle());
        } finally {
            $connection->close();

            if (\is_resource($clientStream)) {
                \fclose($clientStream);
            }
        }
    }

    #[Test]
    public function waitingWriteWithoutCloseTokenTimesOutAndCleansWatchers(): void
    {
        [$serverStream, $clientStream] = $this->createTcpPair();
        $connection = new Connection(4, $serverStream, 'local', 'local', new ServerOptions(), $this->loop);

        try {
            $driver = async(function () use ($connection, $clientStream): array {
                $timedOut = false;

                try {
                    $connection->write(\str_repeat('z', 8 * 1024 * 1024), 0.02);
                } catch (\Renesans\Server\Exception\TimeoutException) {
                    $timedOut = true;
                }

                \fwrite($clientStream, 'ok');
                $read = $connection->read(2, 0.5);

                return [$timedOut, $connection->isClosed(), $read];
            });

            [$timedOut, $closed, $read] = $this->awaitFuture($driver);

            $this->assertTrue($timedOut);
            $this->assertFalse($closed);
            $this->assertSame('ok', $read);
            $connection->close();
            $this->assertTrue($this->loop->isIdle());
        } finally {
            $connection->close();

            if (\is_resource($clientStream)) {
                \fclose($clientStream);
            }
        }
    }

    /**
     * @return array{resource, resource}
     */
    private function createTcpPair(): array
    {
        // Буферы задаются в контексте сокета: ext-sockets может отсутствовать,
        // а без ограничения 8 MiB на хостах с автотюнингом TCP пишутся целиком.
        $context = \stream_context_create([
            'socket' => [
                'so_sndbuf' => 65536,
                'so_rcvbuf' => 65536,
            ],
        ]);
        $errno = 0;
        $errstr = '';
        $listener = \stream_socket_server(
            'tcp://127.0.0.1:0',
            $errno,
            $errstr,
            \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN,
            $context,
        );
        $this->assertIsResource($listener);
        $name = \stream_socket_get_name($listener, false);
        $client = \stream_socket_client(
            'tcp://' . $name,
            $errno,
            $errstr,
            1.0,
            \STREAM_CLIENT_CONNECT,
            $context,
        );
        $this->assertIsResource($client);
        $accepted = \stream_socket_accept($listener, 1.0);
        $this->assertIsResource($accepted);
        \fclose($listener);
        \stream_set_blocking($accepted, false);
        \stream_set_blocking($client, false);
        $this->constrainSocketBuffers($accepted);
        $this->constrainSocketBuffers($client);

        return [$accepted, $client];
    }
}
