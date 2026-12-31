<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Postgres\Internal\Protocol;
use Renesans\Database\Postgres\Internal\TlsConfig;
use Renesans\Database\Postgres\Internal\TlsHandshake;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\awaitReadable;

final class TlsHandshakeTest extends TestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    #[Test]
    public function doesNothingWhenTlsDisabled(): void
    {
        [$client, $server] = $this->pair();
        $config = TlsConfig::fromOptions(new ConnectionOptions('pgsql'), 'localhost');

        $this->runCoroutine(fn () => TlsHandshake::negotiate($client, $config, \hrtime(true) + 1_000_000_000));

        self::assertSame('', $this->drain($server));
    }

    #[Test]
    public function fallsBackToPlaintextWhenServerRejectsSslInPreferMode(): void
    {
        [$client, $server] = $this->pair();
        \fwrite($server, 'N');
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('pgsql', options: ['sslmode' => 'prefer']),
            'localhost',
        );

        $this->runCoroutine(fn () => TlsHandshake::negotiate($client, $config, \hrtime(true) + 1_000_000_000));

        self::assertSame(Protocol::sslRequest(), $this->drain($server));
    }

    #[Test]
    public function rejectsPlaintextFallbackWhenEncryptionRequired(): void
    {
        [$client, $server] = $this->pair();
        \fwrite($server, 'N');
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('pgsql', options: ['sslmode' => 'require']),
            'localhost',
        );

        $error = null;

        try {
            $this->runCoroutine(fn () => TlsHandshake::negotiate($client, $config, \hrtime(true) + 1_000_000_000));
        } catch (ConnectionException $caught) {
            $error = $caught;
        }

        self::assertInstanceOf(ConnectionException::class, $error);
        self::assertStringContainsString('requires encryption', $error->getMessage());
        self::assertSame(Protocol::sslRequest(), $this->drain($server));
    }

    #[Test]
    public function rejectsUnexpectedNegotiationResponse(): void
    {
        [$client, $server] = $this->pair();
        \fwrite($server, 'X');
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('pgsql', options: ['sslmode' => 'prefer']),
            'localhost',
        );

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Unexpected PostgreSQL SSL negotiation response');

        $this->runCoroutine(fn () => TlsHandshake::negotiate($client, $config, \hrtime(true) + 1_000_000_000));
    }

    #[Test]
    public function rejectsServerCloseDuringSslNegotiation(): void
    {
        [$client, $server] = $this->pair();
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('pgsql', options: ['sslmode' => 'prefer']),
            'localhost',
        );
        $serverFuture = async(static function () use ($server): void {
            awaitReadable($server);
            @\fread($server, 1024);
            @\fclose($server);
        });
        self::assertInstanceOf(Future::class, $serverFuture);
        $clientFuture = async(
            fn () => TlsHandshake::negotiate($client, $config, \hrtime(true) + 1_000_000_000),
        );
        self::assertInstanceOf(Future::class, $clientFuture);
        $deadline = \hrtime(true) + 3_000_000_000;

        while (!$clientFuture->isSettled() || !$serverFuture->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                self::fail('Coroutines did not finish in time');
            }

            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, \min(20_000_000, $deadline - $now))));
        }

        $serverFuture->await();
        $error = null;

        try {
            $clientFuture->await();
        } catch (ConnectionException $caught) {
            $error = $caught;
        }

        self::assertInstanceOf(ConnectionException::class, $error);
        self::assertStringContainsString('closed connection during SSL negotiation', $error->getMessage());
    }

    /**
     * @return array{0: resource, 1: resource}
     */
    private function pair(): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);

        if ($pair === false) {
            self::fail('Unable to create socket pair');
        }

        \stream_set_blocking($pair[0], false);
        \stream_set_blocking($pair[1], false);

        return [$pair[0], $pair[1]];
    }

    private function drain(mixed $stream): string
    {
        $data = '';

        while (true) {
            $chunk = @\fread($stream, 65536);

            if ($chunk === false || $chunk === '') {
                return $data;
            }

            $data .= $chunk;
        }
    }

    private function runCoroutine(callable $callback): mixed
    {
        $future = async($callback);
        self::assertInstanceOf(Future::class, $future);
        $deadline = \hrtime(true) + 3_000_000_000;

        while (!$future->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                self::fail('Coroutine did not finish in time');
            }

            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, \min(20_000_000, $deadline - $now))));
        }

        return $future->await();
    }
}
