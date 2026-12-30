<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Deferred;
use Renesans\EventLoop\Loop;
use Renesans\Server\Connection;
use Renesans\Server\Exception\LimitExceededException;
use Renesans\Server\Exception\ServerException;
use Renesans\Server\Exception\TimeoutException;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;
use Renesans\Server\UdpDatagram;
use Renesans\Server\UdpSocket;
use Renesans\Server\Tests\Support\TlsTestHelper;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/ServerTestCase.php';
require_once __DIR__ . '/Support/TlsTestHelper.php';

final class ServerSafetyTest extends ServerTestCase
{
    /** @var list<Connection> */
    private array $connections = [];

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }

        $this->connections = [];
        parent::tearDown();
    }

    /**
     * @return array{Connection, resource}
     */
    private function directConnection(?ServerOptions $options = null): array
    {
        $listener = \stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $name = \stream_socket_get_name($listener, false);
        $this->assertIsString($name);
        $client = \stream_socket_client('tcp://' . $name);
        $this->assertIsResource($client);
        $accepted = \stream_socket_accept($listener, 1.0);
        $this->assertIsResource($accepted);
        \fclose($listener);
        \stream_set_blocking($accepted, false);
        \stream_set_blocking($client, false);
        $connection = new Connection(1, $accepted, 'local', 'local', $options ?? new ServerOptions(), $this->loop);
        $this->connections[] = $connection;

        return [$connection, $client];
    }

    #[Test]
    public function isReadEofObservesBufferedBytesAndEofWithoutActiveReadWaiter(): void
    {
        [$connection, $client] = $this->directConnection();
        \fwrite($client, 'abcdef');
        \stream_socket_shutdown($client, \STREAM_SHUT_WR);
        $deadline = \microtime(true) + 1.0;

        while (!$connection->isReadEof()) {
            $this->assertLessThan($deadline, \microtime(true));
            $this->loop->runOnce(\Time\Duration::fromMilliseconds(1));
        }

        $this->assertTrue($connection->isReadEof());
        $this->assertSame('abcdef', $connection->read());
        $this->assertSame('', $connection->read());
        \fclose($client);
    }

    #[Test]
    public function idleTimeoutIsFallbackOnlyAndDoesNotShortenReadTimeout(): void
    {
        [$connection, $client] = $this->directConnection(new ServerOptions(readTimeout: 0.25, idleTimeout: 0.02));
        $future = async(static function () use ($connection): string {
            try {
                $connection->read();
                return 'none';
            } catch (TimeoutException) {
                return 'timeout';
            }
        });

        $started = \microtime(true);
        $this->awaitFuture($future, 1.0);
        $elapsed = \microtime(true) - $started;
        $this->assertSame('timeout', await($future));
        $this->assertGreaterThanOrEqual(0.2, $elapsed);
        \fclose($client);
    }

    #[Test]
    public function concurrentReadDetectedOnBufferedFastPath(): void
    {
        [$connection, $client] = $this->directConnection();
        $error = null;
        $line = null;
        $driver = async(function () use ($connection, $client, &$error, &$line): void {
            $first = async(static function () use ($connection, &$line): void {
                $line = $connection->readLine();
            });
            delay(0.02);
            \fwrite($client, 'partial');
            delay(0.02);

            try {
                $connection->read();
            } catch (\LogicException $caught) {
                $error = $caught;
            }

            \fwrite($client, "\n");
            await($first);
        });

        $this->awaitFuture($driver, 1.0);
        $this->assertInstanceOf(\LogicException::class, $error);
        $this->assertSame("partial\n", $line);
    }

    #[Test]
    public function globalReadBufferBudgetIsEnforced(): void
    {
        $error = null;
        $done = new Deferred($this->loop);
        $server = $this->createServer(
            '127.0.0.1:0',
            new ServerOptions(readChunkSize: 1024, maxTotalReadBufferBytes: 1536),
        );
        $server->onConnection(static function (Connection $connection) use (&$error, $done): void {
            try {
                $connection->readExactly(4096, 1.0);
            } catch (\Throwable $caught) {
                $error = $caught;
            }

            $done->resolve(null);
        });
        $server->start();
        $driver = async(function () use ($server, $done): void {
            $client = $this->connect($server->getAddress());
            $this->clientWriteAll($client, \str_repeat('a', 4096));
            await($done->getFuture());
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);
        });

        $this->awaitFuture($driver, 2.0);
        $this->assertInstanceOf(LimitExceededException::class, $error);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function restartCancelsOldForceCloseTimer(): void
    {
        $server = $this->createServer();
        $server->onConnection(static function (Connection $connection): void {
            try {
                while (($line = $connection->readLine(1024, 2.0)) !== null && $line !== '') {
                    $connection->write($line);
                }
            } catch (\Throwable) {
            }
        });
        $server->start();
        $driver = async(function () use ($server): array {
            $first = $this->connect($server->getAddress());
            $this->clientWriteAll($first, "old\n");
            $old = $this->clientReadExactly($first, 4);
            $server->stop(0.05);
            $server->start();
            $second = $this->connect($server->getAddress());
            $this->clientWriteAll($second, "new\n");
            $new = $this->clientReadExactly($second, 4);
            delay(0.08);
            $this->clientWriteAll($second, "again\n");
            $again = $this->clientReadExactly($second, 6);
            \fclose($first);
            \fclose($second);
            $server->stop(0.5);

            return [$old, $new, $again];
        });
        $this->assertSame(["old\n", "new\n", "again\n"], $this->awaitFuture($driver));
        $this->drainLoop();
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function acceptErrorHandlerExceptionDoesNotBreakBackoff(): void
    {
        $server = $this->createServer();
        $server->setAcceptErrorHandler(static function (): void {
            throw new \RuntimeException('handler failed');
        });
        $server->start();
        $serverReflection = new \ReflectionClass($server);
        $watcherProperty = $serverReflection->getProperty('acceptWatcher');
        $watcher = $watcherProperty->getValue($server);
        $this->assertNotNull($watcher);
        $failureMethod = $serverReflection->getMethod('handleAcceptFailure');
        \error_clear_last();
        @\trigger_error('stream_socket_accept(): Accept failed: Too many open files', \E_USER_WARNING);
        $failureMethod->invoke($server, $watcher);
        $this->assertSame(1, $server->getAcceptFailureCount());
        $timerProperty = $serverReflection->getProperty('acceptBackoffTimer');
        $this->assertNotNull($timerProperty->getValue($server));
        $server->stop();
        $this->drainLoop();
    }

    #[Test]
    public function tlsRejectsInvalidCertificateAndKeepsWorkingContextOnFailedReload(): void
    {
        $helper = new TlsTestHelper();
        $cert = $helper->createCertificate('one');
        $invalid = \dirname($cert['cert']) . '/invalid.pem';
        \file_put_contents($invalid, "not a certificate\n");
        $other = $helper->createCertificate('other');
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(
            tls: new TlsOptions($cert['cert'], $cert['key']),
        ));
        $server->onConnection(static function (Connection $connection): void {
            $connection->write($connection->read());
        });

        try {
            $server->start();

            foreach ([
                new TlsOptions($invalid),
                new TlsOptions($other['cert'], $cert['key']),
            ] as $bad) {
                try {
                    $server->reloadTlsCertificates($bad);
                    $this->fail('Expected invalid TLS options to be rejected');
                } catch (ServerException) {
                    $this->addToAssertionCount(1);
                }
            }

            $driver = async(function () use ($server): string {
                $client = TlsTestHelper::connectTls($server->getAddress(), 'http/1.1');
                $this->clientWriteAll($client, 'still');
                $reply = $this->clientReadExactly($client, 5);
                \fclose($client);
                delay(0.01);
                $server->stop(0.5);

                return $reply;
            });
            $this->assertSame('still', $this->awaitFuture($driver));
        } finally {
            $server->stop(0.5);
            $helper->cleanup();
        }
    }

    #[Test]
    public function udpHandlerExceptionDoesNotDropRemainingDatagramsAndDestructorStops(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });
        $server = new UdpSocket('127.0.0.1:0', $this->loop, true);
        $client = new UdpSocket('127.0.0.1:0', $this->loop);
        $received = [];
        $server->onDatagram(static function (UdpDatagram $datagram) use (&$received): void {
            $received[] = $datagram->data;

            if ($datagram->data === 'boom') {
                throw new \RuntimeException('handler failed');
            }
        });
        $server->start();
        $client->start();

        try {
            $client->sendTo('boom', $server->getAddress());
            $client->sendTo('ok', $server->getAddress());
            $this->waitFor(static function () use (&$received, &$errors): bool {
                return \count($received) === 2 && \count($errors) === 1;
            });
            $this->assertSame(['boom', 'ok'], $received);
            $this->assertSame(['handler failed'], $errors);
        } finally {
            $client->stop();
            $server->stop();
        }

        $socket = new UdpSocket('127.0.0.1:0', $this->loop);
        $weak = \WeakReference::create($socket);
        $socket->start();
        $this->assertTrue($socket->isRunning());
        unset($socket);
        \gc_collect_cycles();
        $this->assertNull($weak->get());
        $this->drainLoop();
    }
}
