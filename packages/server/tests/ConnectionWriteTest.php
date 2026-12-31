<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Server\Connection;
use Renesans\Server\Exception\ConnectionClosedException;
use Renesans\Server\Exception\TimeoutException;
use Renesans\Server\ServerOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/ServerTestCase.php';

final class ConnectionWriteTest extends ServerTestCase
{
    #[Test]
    public function writeLargeDataWithSlowReaderPreservesContent(): void
    {
        $payload = '';
        for ($i = 0; $i < 1024; $i++) {
            $payload .= \str_repeat(\chr($i % 256), 1024);
        }
        $this->assertSame(1048576, \strlen($payload));

        $server = $this->createServer();
        $server->onConnection(static function ($connection) use ($payload): void {
            $connection->write($payload);
        });
        $server->start();

        $driver = async(function () use ($server, $payload): string {
            $client = $this->connect($server->getAddress());
            $received = '';
            $length = \strlen($payload);

            while (\strlen($received) < $length) {
                $chunk = @\fread($client, 8192);

                if ($chunk === false) {
                    throw new \RuntimeException('Client read failed');
                }

                if ($chunk === '') {
                    if (\feof($client)) {
                        break;
                    }

                    \Renesans\Coroutine\awaitReadable($client);
                    continue;
                }

                $received .= $chunk;
                delay(0.0005);
            }

            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $received;
        });

        $received = $this->awaitFuture($driver, 2.5);
        $this->assertSame(\strlen($payload), \strlen($received));
        $this->assertSame(\hash('sha256', $payload), \hash('sha256', $received));
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function concurrentWritesAreSerializedWithoutInterleaving(): void
    {
        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            $writes = [];

            foreach (['A', 'B', 'C', 'D', 'E'] as $letter) {
                $writes[] = async(static function () use ($connection, $letter): void {
                    $connection->write(\str_repeat($letter, 10000) . "\n");
                });
            }

            await(\Renesans\Coroutine\Future::all($writes));
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $client = $this->connect($server->getAddress());
            $total = 5 * 10001;
            $received = $this->clientReadExactly($client, $total);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $received;
        });

        $received = $this->awaitFuture($driver, 2.0);
        $lines = \explode("\n", \rtrim($received, "\n"));
        $this->assertCount(5, $lines);

        $letters = [];

        foreach ($lines as $line) {
            $this->assertSame(10000, \strlen($line));
            $this->assertSame(1, \preg_match('/^(.)\1{9999}$/', $line));
            $letters[] = $line[0];
        }

        \sort($letters);
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], $letters);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function emptyWriteIsNoOpAndWriteAfterCloseThrows(): void
    {
        $errors = [];
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$errors, $done): void {
            try {
                $connection->write('');
                $connection->write(' ');

                try {
                    $connection->write('');
                    $connection->close();
                    $connection->write('x');
                } catch (ConnectionClosedException) {
                    $errors[] = 'write';
                }

                try {
                    $connection->write('x');
                } catch (ConnectionClosedException) {
                    $errors[] = 'write-empty';
                }
            } finally {
                $done->resolve(null);
            }
        });
        $server->start();

        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            await($done->getFuture());
            \fclose($client);
            $server->stop(0.5);
        });
        $this->awaitFuture($driver);

        $this->assertSame(['write', 'write-empty'], $errors);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function writeTimeoutOnFullBufferLeavesConnectionOpen(): void
    {
        [$serverStream, $clientStream] = $this->createTcpPair();
        $connection = new Connection(1, $serverStream, 'local', 'local', new ServerOptions(), $this->loop);

        try {
            $driver = async(function () use ($connection): array {
                $started = \hrtime(true);
                $timedOut = false;

                try {
                    $connection->write(\str_repeat('x', 8 * 1024 * 1024), 0.05);
                } catch (TimeoutException) {
                    $timedOut = true;
                }

                $elapsed = (\hrtime(true) - $started) / 1_000_000_000;

                return [$timedOut, $elapsed, $connection->isClosed()];
            });

            [$timedOut, $elapsed, $closed] = $this->awaitFuture($driver);

            $this->assertTrue($timedOut);
            $this->assertGreaterThanOrEqual(0.04, $elapsed);
            $this->assertLessThan(1.0, $elapsed);
            $this->assertFalse($closed);
            $connection->close();
            $this->assertTrue($this->loop->isIdle());
        } finally {
            $connection->close();

            if (\is_resource($clientStream)) {
                \fclose($clientStream);
            }
        }
    }

    #[Test]
    public function writeUsesConfiguredDefaultTimeout(): void
    {
        [$serverStream, $clientStream] = $this->createTcpPair();
        $connection = new Connection(
            1,
            $serverStream,
            'local',
            'local',
            new ServerOptions(writeTimeout: 0.03),
            $this->loop,
        );

        try {
            $driver = async(function () use ($connection): array {
                $started = \hrtime(true);
                $timedOut = false;

                try {
                    $connection->write(\str_repeat('y', 8 * 1024 * 1024));
                } catch (TimeoutException) {
                    $timedOut = true;
                }

                return [$timedOut, (\hrtime(true) - $started) / 1_000_000_000];
            });

            [$timedOut, $elapsed] = $this->awaitFuture($driver);

            $this->assertTrue($timedOut);
            $this->assertGreaterThanOrEqual(0.025, $elapsed);
            $this->assertLessThan(1.0, $elapsed);
            $connection->close();
            $this->assertTrue($this->loop->isIdle());
        } finally {
            $connection->close();

            if (\is_resource($clientStream)) {
                \fclose($clientStream);
            }
        }
    }

    #[Test]
    public function cancelWaitingWriterDoesNotBreakActiveWriter(): void
    {
        [$serverStream, $clientStream] = $this->createTcpPair();
        $connection = new Connection(1, $serverStream, 'local', 'local', new ServerOptions(), $this->loop);
        $payload = \str_repeat('0123456789abcdef', 524288);
        $received = '';

        try {
            $driver = async(function () use ($connection, $clientStream, $payload, &$received): void {
                $reader = async(static function () use ($clientStream, $payload, &$received): void {
                    $length = \strlen($payload);

                    while (\strlen($received) < $length) {
                        $chunk = @\fread($clientStream, 65536);

                        if ($chunk === false) {
                            throw new \RuntimeException('Reader failed');
                        }

                        if ($chunk === '') {
                            if (\feof($clientStream)) {
                                break;
                            }

                            \Renesans\Coroutine\awaitReadable($clientStream);
                            continue;
                        }

                        $received .= $chunk;
                        delay(0.0005);
                    }
                });

                $active = async(static fn () => $connection->write($payload));
                delay(0.002);
                $waiting = Coroutine::create(static fn () => $connection->write('DO-NOT-APPEAR'));
                delay(0.002);
                $waiting->cancel();

                await($active);
                await($reader);

                try {
                    await($waiting->getFuture());
                } catch (\Renesans\Coroutine\Exception\OperationCancelledException) {
                }
            });

            $this->awaitFuture($driver, 3.0);
            $this->assertSame(\strlen($payload), \strlen($received));
            $this->assertSame($payload, $received);
            $this->assertSame('', @\fread($clientStream, 64));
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

    #[Test]
    public function directConnectionRejectsNonResourceStream(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->connectionWithStream('not-a-resource');
    }

    #[Test]
    public function directConnectionAccessorsExposeMetadata(): void
    {
        [$serverStream, $clientStream] = $this->createTcpPair();
        $options = new ServerOptions();
        $connection = new Connection(7, $serverStream, 'peer:1', 'local:2', $options, $this->loop);

        $this->assertSame(7, $connection->getId());
        $this->assertSame('peer:1', $connection->getRemoteAddress());
        $this->assertSame('local:2', $connection->getLocalAddress());
        $this->assertSame($options, $connection->getOptions());
        $this->assertIsResource($connection->getStream());
        $this->assertFalse($connection->isClosed());

        $connection->close();
        $this->assertTrue($connection->isClosed());
        $this->assertNull($connection->getStream());

        if (\is_resource($clientStream)) {
            \fclose($clientStream);
        }
    }

    private function connectionWithStream(mixed $stream): Connection
    {
        return new Connection(1, $stream, 'a', 'b', new ServerOptions(), $this->loop);
    }
}
