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

final class ConnectionReadTest extends ServerTestCase
{
    #[Test]
    public function readReturnsChunksAndEofWithoutHanging(): void
    {
        $received = '';
        $eofFlag = false;
        $afterEof = null;
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$received, &$eofFlag, &$afterEof): void {
            while (($chunk = $connection->read()) !== '') {
                $received .= $chunk;
            }

            $eofFlag = $connection->isReadEof();
            $afterEof = $connection->read();
            $connection->write($received);
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $client = $this->connect($server->getAddress());
            \fwrite($client, 'hel');
            delay(0.01);
            \fwrite($client, 'lo');
            \stream_socket_shutdown($client, \STREAM_SHUT_WR);
            $reply = $this->clientReadExactly($client, 5);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $reply;
        });

        $this->assertSame('hello', $this->awaitFuture($driver));
        $this->assertSame('hello', $received);
        $this->assertTrue($eofFlag);
        $this->assertSame('', $afterEof);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readFastPathDoesNotSuspendWhenDataIsReady(): void
    {
        $ran = false;
        $suspended = null;
        $data = null;
        $done = new Deferred($this->loop);
        $loop = $this->loop;
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$ran, &$suspended, &$data, $done, $loop): void {
            $loop->queue(static function () use (&$ran): void {
                $ran = true;
            });
            $data = $connection->read();
            $suspended = $ran;
            $done->resolve(null);
        });
        $server->start();

        $client = $this->connect($server->getAddress());
        \fwrite($client, 'ready');

        $driver = async(function () use ($server, $done): void {
            await($done->getFuture());
            $server->stop(0.5);
        });
        $this->awaitFuture($driver);

        $this->assertSame('ready', $data);
        $this->assertFalse($suspended);
        $this->assertSame($ran, true);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readRespectsMaxLengthAndSharedBuffer(): void
    {
        $parts = [];
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$parts, $done): void {
            $parts[] = $connection->read(3, 1.0);
            $parts[] = $connection->read(3, 1.0);
            $parts[] = $connection->read(10, 1.0);
            $done->resolve(null);
        });
        $server->start();

        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            \fwrite($client, 'abcdef');
            delay(0.01);
            \fwrite($client, 'ghi');
            await($done->getFuture());
            \fclose($client);
            $server->stop(0.5);
        });
        $this->awaitFuture($driver);

        $this->assertSame(['abc', 'def', 'ghi'], $parts);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readExactlyWaitsForSplitPackets(): void
    {
        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            $data = $connection->readExactly(10, 1.0);
            $connection->write($data);
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $client = $this->connect($server->getAddress());
            \fwrite($client, 'ab');
            delay(0.01);
            \fwrite($client, 'cdef');
            delay(0.01);
            \fwrite($client, 'ghij');
            $reply = $this->clientReadExactly($client, 10);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $reply;
        });

        $this->assertSame('abcdefghij', $this->awaitFuture($driver));
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readExactlyUsesSingleDeadlineAcrossChunks(): void
    {
        $timedOut = false;
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$timedOut, $done): void {
            try {
                $connection->readExactly(6, 0.06);
            } catch (TimeoutException) {
                $timedOut = true;
            }
            $done->resolve(null);
        });
        $server->start();

        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            \fwrite($client, 'a');
            delay(0.04);
            \fwrite($client, 'b');
            delay(0.04);
            await($done->getFuture());
            \fclose($client);
            $server->stop(0.5);
        });

        $this->awaitFuture($driver);
        $this->assertTrue($timedOut);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readExactlyThrowsOnEarlyEof(): void
    {
        $error = null;
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$error, $done): void {
            try {
                $connection->readExactly(5, 1.0);
            } catch (\Throwable $exception) {
                $error = $exception;
            }
            $done->resolve(null);
        });
        $server->start();

        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            \fwrite($client, 'ab');
            \stream_socket_shutdown($client, \STREAM_SHUT_WR);
            await($done->getFuture());
            \fclose($client);
            $server->stop(0.5);
        });
        $this->awaitFuture($driver);

        $this->assertInstanceOf(\Renesans\Server\Exception\ConnectionClosedException::class, $error);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readExactlyRejectsNegativeLengthAndReturnsEmptyForZero(): void
    {
        $error = null;
        $empty = null;
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$error, &$empty, $done): void {
            $empty = $connection->readExactly(0);
            try {
                $connection->readExactly(-1);
            } catch (\InvalidArgumentException $exception) {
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

        $this->assertSame('', $empty);
        $this->assertInstanceOf(\InvalidArgumentException::class, $error);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readTimeoutKeepsConnectionAlive(): void
    {
        $timedOut = false;
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(readTimeout: 0.05));
        $server->onConnection(static function ($connection) use (&$timedOut): void {
            try {
                $connection->read();
            } catch (TimeoutException) {
                $timedOut = true;
            }
            $data = $connection->read();
            $connection->write($data);
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $client = $this->connect($server->getAddress());
            delay(0.08);
            \fwrite($client, 'late');
            $reply = $this->clientReadExactly($client, 4);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $reply;
        });

        $this->assertSame('late', $this->awaitFuture($driver));
        $this->assertTrue($timedOut);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function explicitReadTimeoutArgumentWorks(): void
    {
        $timedOut = false;
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$timedOut, $done): void {
            try {
                $connection->read(0, 0.02);
            } catch (TimeoutException) {
                $timedOut = true;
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

        $this->assertTrue($timedOut);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readLineHandlesMultipleLinesAndRemainderAtEof(): void
    {
        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            $lines = [];

            while (($line = $connection->readLine(64, 1.0)) !== null) {
                $lines[] = $line;
            }

            $connection->write(\implode('|', $lines));
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $client = $this->connect($server->getAddress());
            \fwrite($client, "one\ntwo\r\nthree");
            \stream_socket_shutdown($client, \STREAM_SHUT_WR);
            $reply = $this->clientReadExactly($client, 16);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $reply;
        });

        $this->assertSame("one\n|two\r\n|three", $this->awaitFuture($driver));
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readLineThenReadConsumesBufferedRemainder(): void
    {
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(readChunkSize: 64));
        $server->onConnection(static function ($connection): void {
            $line = $connection->readLine(32, 1.0);
            $rest = $connection->readExactly(9, 1.0);
            $tail = $connection->read(0, 1.0);
            $connection->write(($line ?? '') . $rest . '|' . $tail);
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $client = $this->connect($server->getAddress());
            \fwrite($client, "first\nrest-data");
            \stream_socket_shutdown($client, \STREAM_SHUT_WR);
            $reply = $this->clientReadExactly($client, 16);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $reply;
        });

        $this->assertSame("first\nrest-data|", $this->awaitFuture($driver));
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readLineReturnsNullOnImmediateEof(): void
    {
        $result = 'unset';
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$result, $done): void {
            $result = $connection->readLine(16, 1.0);
            $done->resolve(null);
        });
        $server->start();

        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            \stream_socket_shutdown($client, \STREAM_SHUT_WR);
            await($done->getFuture());
            \fclose($client);
            $server->stop(0.5);
        });
        $this->awaitFuture($driver);

        $this->assertNull($result);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readLineThrowsLimitExceededWithoutReadingForever(): void
    {
        $error = null;
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$error, $done): void {
            try {
                $connection->readLine(5, 1.0);
            } catch (\Throwable $exception) {
                $error = $exception;
            }
            $done->resolve(null);
        });
        $server->start();

        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            \fwrite($client, "123456\n");
            await($done->getFuture());
            \fclose($client);
            $server->stop(0.5);
        });
        $this->awaitFuture($driver);

        $this->assertInstanceOf(LimitExceededException::class, $error);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readLineAllowsExactMaxLengthIncludingNewline(): void
    {
        $line = null;
        $done = new Deferred($this->loop);
        $server = $this->createServer();
        $server->onConnection(static function ($connection) use (&$line, $done): void {
            $line = $connection->readLine(6, 1.0);
            $done->resolve(null);
        });
        $server->start();

        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            \fwrite($client, "12345\n");
            await($done->getFuture());
            \fclose($client);
            $server->stop(0.5);
        });
        $this->awaitFuture($driver);

        $this->assertSame("12345\n", $line);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function readLineRemainderWithoutNewlineAtEofIsReturned(): void
    {
        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            $first = $connection->readLine(4, 1.0);
            $second = $connection->readLine(8, 1.0);
            $connection->write(($first ?? '') . '|' . ($second ?? ''));
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $client = $this->connect($server->getAddress());
            \fwrite($client, "ab\ncdef");
            \stream_socket_shutdown($client, \STREAM_SHUT_WR);
            $reply = $this->clientReadExactly($client, 8);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $reply;
        });

        $this->assertSame("ab\n|cdef", $this->awaitFuture($driver));
        $this->assertTrue($this->loop->isIdle());
    }
}
