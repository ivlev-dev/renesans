<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Server\ServerOptions;
use Renesans\Server\TcpServer;
use Time\Duration;

use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\awaitWritable;

abstract class ServerTestCase extends TestCase
{
    protected EventLoop $loop;

    /** @var list<TcpServer> */
    private array $servers = [];

    /** @var list<resource> */
    private array $clients = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            if (\is_resource($client)) {
                @\fclose($client);
            }
        }

        $this->clients = [];

        foreach ($this->servers as $server) {
            try {
                $server->stop(null);
            } catch (\Throwable) {
            }
        }

        $this->servers = [];
        Loop::reset();
    }

    protected function createServer(string $address = '127.0.0.1:0', ?ServerOptions $options = null): TcpServer
    {
        $server = new TcpServer($address, $options, $this->loop);
        $this->servers[] = $server;

        return $server;
    }

    /**
     * @return resource
     */
    protected function connect(string $address, float $timeout = 1.0): mixed
    {
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client(
            'tcp://' . $address,
            $errno,
            $errstr,
            $timeout,
            \STREAM_CLIENT_CONNECT,
        );

        $this->assertIsResource($stream, \sprintf('Failed to connect to %s: [%d] %s', $address, $errno, $errstr));
        \stream_set_blocking($stream, false);
        $this->clients[] = $stream;

        return $stream;
    }

    /**
     * @param Future<mixed> $future
     */
    protected function awaitFuture(Future $future, float $timeout = 1.5): mixed
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }

        return $future->await();
    }

    /**
     * Ограничивает буферы loopback-сокета, чтобы запись 8 MiB гарантированно
     * упиралась в backpressure на хостах с автотюнингом TCP-буферов.
     */
    protected function constrainSocketBuffers(mixed $stream): void
    {
        if (!\function_exists('socket_import_stream') || !\is_resource($stream)) {
            return;
        }

        $socket = @\socket_import_stream($stream);

        if ($socket === false) {
            return;
        }

        @\socket_set_option($socket, \SOL_SOCKET, \SO_SNDBUF, 65536);
        @\socket_set_option($socket, \SOL_SOCKET, \SO_RCVBUF, 65536);
    }

    protected function waitFor(callable $condition, float $timeout = 1.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Condition was not satisfied in time');
            }

            $remaining = \min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }
    }

    protected function drainLoop(float $timeout = 1.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$this->loop->isIdle()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Event loop did not become idle in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }
    }

    /**
     * @param resource $stream
     */
    protected function clientWriteAll(mixed $stream, string $data): void
    {
        $offset = 0;
        $total = \strlen($data);

        while ($offset < $total) {
            $written = @\fwrite($stream, \substr($data, $offset, 65536));

            if ($written === false) {
                throw new \RuntimeException('Client write failed');
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            if (\feof($stream)) {
                throw new \RuntimeException('Client connection closed while writing');
            }

            awaitWritable($stream);
        }
    }

    /**
     * @param resource $stream
     */
    protected function clientReadExactly(mixed $stream, int $length): string
    {
        $buffer = '';

        while (\strlen($buffer) < $length) {
            $chunk = @\fread($stream, \max(1, $length - \strlen($buffer)));

            if ($chunk === false) {
                throw new \RuntimeException('Client read failed');
            }

            if ($chunk === '') {
                if (\feof($stream)) {
                    throw new \RuntimeException('Client connection closed while reading');
                }

                awaitReadable($stream);

                continue;
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }

    /**
     * @param resource $stream
     */
    protected function clientReadAll(mixed $stream): string
    {
        $buffer = '';

        while (true) {
            $chunk = @\fread($stream, 65536);

            if ($chunk === false) {
                throw new \RuntimeException('Client read failed');
            }

            if ($chunk === '') {
                if (\feof($stream)) {
                    return $buffer;
                }

                awaitReadable($stream);

                continue;
            }

            $buffer .= $chunk;
        }
    }
}
