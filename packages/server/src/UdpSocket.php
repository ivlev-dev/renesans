<?php

declare(strict_types=1);

namespace Renesans\Server;

use InvalidArgumentException;
use LogicException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\StreamWatcher;
use Renesans\Server\Exception\ServerAlreadyRunningException;
use Renesans\Server\Exception\ServerException;

final class UdpSocket
{
    private readonly string $address;

    private readonly EventLoop $loop;

    /** @var resource|null */
    private mixed $socket = null;

    private ?StreamWatcher $watcher = null;

    private bool $running = false;

    private string $boundAddress = '';

    private string $host = '';

    private int $port = 0;

    /** @var list<callable(UdpDatagram): void> */
    private array $handlers = [];

    public function __construct(
        string $address = '127.0.0.1:0',
        ?EventLoop $loop = null,
        private readonly bool $reusePort = false,
    ) {
        $this->address = self::normalizeAddress($address);
        $this->loop = $loop ?? Loop::get();
    }

    /**
     * @param callable(UdpDatagram): void $handler
     */
    public function onDatagram(callable $handler): self
    {
        $this->handlers[] = $handler;

        return $this;
    }

    public function start(): void
    {
        if ($this->running) {
            throw new ServerAlreadyRunningException('UDP socket is already started');
        }

        $socketOptions = [
            'so_reuseaddr' => true,
        ];

        if ($this->reusePort) {
            $socketOptions['so_reuseport'] = true;
        }

        $context = \stream_context_create([
            'socket' => $socketOptions,
        ]);
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $socket = @\stream_socket_server(
            $this->address,
            $errno,
            $errstr,
            \STREAM_SERVER_BIND,
            $context,
        );

        if ($socket === false) {
            throw new ServerException(
                \sprintf('Failed to bind UDP socket on %s: [%d] %s', $this->address, $errno, $errstr),
                (int) $errno,
            );
        }

        \stream_set_blocking($socket, false);
        $bound = \stream_socket_get_name($socket, false);

        if ($bound === false || $bound === '') {
            \fclose($socket);

            throw new ServerException('Failed to determine bound UDP address');
        }

        $this->socket = $socket;
        $this->boundAddress = $bound;
        [$this->host, $this->port] = self::parseBoundAddress($bound);
        $this->running = true;
        $self = \WeakReference::create($this);
        $this->watcher = $this->loop->onReadable($socket, static function (mixed $stream) use ($self): void {
            $socket = $self->get();

            if ($socket instanceof self) {
                $socket->read($stream);
            }
        });
    }

    public function stop(): void
    {
        if (!$this->running) {
            return;
        }

        $this->watcher?->cancel();
        $this->watcher = null;

        if (\is_resource($this->socket)) {
            \fclose($this->socket);
        }

        $this->socket = null;
        $this->running = false;
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function getAddress(): string
    {
        $this->assertStarted();

        return $this->boundAddress;
    }

    public function getHost(): string
    {
        $this->assertStarted();

        return $this->host;
    }

    public function getPort(): int
    {
        $this->assertStarted();

        return $this->port;
    }

    public function sendTo(string $data, string $peer): int
    {
        $this->assertStarted();
        $socket = $this->socket;

        if (!\is_resource($socket)) {
            throw new LogicException('UDP socket is not started');
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $sent = @\stream_socket_sendto($socket, $data, 0, $peer);

        if ($sent === false) {
            throw new ServerException('Failed to send UDP datagram to ' . $peer);
        }

        return $sent;
    }

    private function read(mixed $stream): void
    {
        if (!\is_resource($stream) || !$this->running) {
            return;
        }

        while ($this->running) {
            $peer = '';
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $data = @\stream_socket_recvfrom($stream, 65535, 0, $peer);

            if ($data === false || $peer === '') {
                return;
            }

            $datagram = new UdpDatagram($data, $peer, $this->boundAddress);

            foreach ($this->handlers as $handler) {
                try {
                    $handler($datagram);
                } catch (\Throwable $error) {
                    $this->loop->queue(static function () use ($error): void {
                        throw $error;
                    });
                }
            }

            if (!$this->isRunning()) {
                return;
            }
        }
    }

    private function assertStarted(): void
    {
        if (!$this->running) {
            throw new LogicException('UDP socket is not started');
        }
    }

    private static function normalizeAddress(string $address): string
    {
        $address = \trim($address);

        if ($address === '') {
            throw new InvalidArgumentException('Address must not be empty');
        }

        $schemePosition = \strpos($address, '://');

        if ($schemePosition !== false) {
            $scheme = \strtolower(\substr($address, 0, $schemePosition));

            if ($scheme !== 'udp') {
                throw new InvalidArgumentException('Only udp scheme is supported');
            }

            $hostPort = \substr($address, $schemePosition + 3);
        } else {
            $hostPort = $address;
        }

        if ($hostPort === '' || !\str_contains($hostPort, ':')) {
            throw new InvalidArgumentException('Address must include a port');
        }

        return 'udp://' . $hostPort;
    }

    /**
     * @return array{string, int}
     */
    private static function parseBoundAddress(string $bound): array
    {
        if (\str_starts_with($bound, '[')) {
            $closing = \strpos($bound, ']');

            if ($closing === false) {
                throw new ServerException('Invalid bound address: ' . $bound);
            }

            return [\substr($bound, 1, $closing - 1), (int) \substr($bound, $closing + 2)];
        }

        $separator = \strrpos($bound, ':');

        if ($separator === false) {
            throw new ServerException('Invalid bound address: ' . $bound);
        }

        return [\substr($bound, 0, $separator), (int) \substr($bound, $separator + 1)];
    }
}
