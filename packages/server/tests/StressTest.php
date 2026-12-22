<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Server\ServerOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/ServerTestCase.php';

final class StressTest extends ServerTestCase
{
    #[Test]
    public function hundredConcurrentConnectionsEchoCorrectly(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $server = $this->createServer('127.0.0.1:0', new ServerOptions(maxConnections: 200));
        $server->onConnection(static function ($connection): void {
            while (($data = $connection->read()) !== '') {
                $connection->write($data);
            }
        });
        $server->start();

        $count = 120;
        $driver = async(function () use ($server, $count): int {
            $clients = [];
            $expected = [];

            for ($i = 0; $i < $count; $i++) {
                $clients[$i] = $this->connect($server->getAddress());
                $expected[$i] = \sprintf('message-%04d', $i);
                $this->clientWriteAll($clients[$i], $expected[$i]);
            }

            $matched = 0;

            for ($i = 0; $i < $count; $i++) {
                $reply = $this->clientReadExactly($clients[$i], \strlen($expected[$i]));

                if ($reply === $expected[$i]) {
                    $matched++;
                }
            }

            foreach ($clients as $client) {
                \fclose($client);
            }

            delay(0.02);
            $server->stop(1.0);

            return $matched;
        });

        $matched = $this->awaitFuture($driver, 4.0);

        $this->assertSame($count, $matched);
        $this->assertSame([], $errors);
        $this->assertFalse($server->isRunning());
        $this->assertSame(0, $server->getConnectionCount());
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function thousandLinesOnOneConnectionAreEchoed(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $server = $this->createServer('127.0.0.1:0', new ServerOptions(readChunkSize: 4096));
        $server->onConnection(static function ($connection): void {
            for ($i = 0; $i < 1000; $i++) {
                $line = $connection->readLine(64, 2.0);

                if ($line === null) {
                    throw new \RuntimeException('Unexpected EOF at line ' . $i);
                }

                $connection->write($line);
            }
        });
        $server->start();

        $payload = '';
        $expectedLength = 0;

        for ($i = 0; $i < 1000; $i++) {
            $line = \sprintf("line-%04d\n", $i);
            $payload .= $line;
            $expectedLength += \strlen($line);
        }

        $driver = async(function () use ($server, $payload, $expectedLength): string {
            $client = $this->connect($server->getAddress());

            foreach (\str_split($payload, 512) as $chunk) {
                $this->clientWriteAll($client, $chunk);
            }

            $reply = $this->clientReadExactly($client, $expectedLength);
            \fclose($client);
            delay(0.02);
            $server->stop(1.0);

            return $reply;
        });

        $reply = $this->awaitFuture($driver, 3.0);

        $this->assertSame($payload, $reply);
        $this->assertSame(1000, \substr_count($reply, "\n"));
        $this->assertSame([], $errors);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function manySequentialRequestsOnSingleConnection(): void
    {
        $server = $this->createServer();
        $server->onConnection(static function ($connection): void {
            for ($i = 0; $i < 500; $i++) {
                $line = $connection->readLine(32, 2.0);

                if ($line === null) {
                    return;
                }

                $connection->write($line);
            }
        });
        $server->start();

        $driver = async(function () use ($server): int {
            $client = $this->connect($server->getAddress());
            $ok = 0;

            for ($i = 0; $i < 500; $i++) {
                $message = "req-$i\n";
                $this->clientWriteAll($client, $message);
                $reply = $this->clientReadExactly($client, \strlen($message));

                if ($reply === $message) {
                    $ok++;
                }
            }

            \fclose($client);
            delay(0.02);
            $server->stop(1.0);

            return $ok;
        });

        $this->assertSame(500, $this->awaitFuture($driver, 3.0));
        $this->assertTrue($this->loop->isIdle());
    }
}
