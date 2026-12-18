<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests\Support;

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\StreamWatcher;

final class LocalUdpDnsServer
{
    /** @var resource */
    private mixed $socket;

    private StreamWatcher $watcher;

    /**
     * @param \Closure(string, string): ?string $handler
     */
    private function __construct(
        EventLoop $loop,
        mixed $socket,
        private readonly \Closure $handler,
    ) {
        $this->socket = $socket;
        $this->watcher = $loop->onReadable($socket, function (mixed $stream): void {
            $peer = '';
            $packet = @\stream_socket_recvfrom($stream, 65535, 0, $peer);

            if (!\is_string($packet) || $packet === '' || !\is_string($peer) || $peer === '') {
                return;
            }

            $response = ($this->handler)($packet, $peer);

            if (\is_string($response)) {
                @\stream_socket_sendto($stream, $response, 0, $peer);
            }
        });
    }

    /**
     * @param \Closure(string, string): ?string $handler
     */
    public static function start(
        EventLoop $loop,
        \Closure $handler,
        string $host = '127.0.0.1',
        int $port = 0,
    ): self {
        $address = match ($host) {
            '::1' => 'udp://[::1]:' . $port,
            default => 'udp://' . $host . ':' . $port,
        };
        $errno = 0;
        $errstr = '';
        $socket = @\stream_socket_server($address, $errno, $errstr, \STREAM_SERVER_BIND);

        if (!\is_resource($socket)) {
            throw new \RuntimeException(\sprintf('Unable to bind UDP server: %s', $errstr));
        }

        return new self($loop, $socket, $handler);
    }

    public function peerAddress(): string
    {
        $name = \stream_socket_get_name($this->socket, false);

        if (!\is_string($name)) {
            throw new \RuntimeException('Unable to determine UDP server address');
        }

        return $name;
    }

    public function port(): int
    {
        $name = $this->peerAddress();
        $position = \strrpos($name, ':');

        if ($position === false) {
            throw new \RuntimeException('Unable to determine UDP server port');
        }

        return (int) \substr($name, $position + 1);
    }

    public function send(string $data, string $peer): void
    {
        if (\is_resource($this->socket)) {
            @\stream_socket_sendto($this->socket, $data, 0, $peer);
        }
    }

    public function close(): void
    {
        $this->watcher->cancel();

        if (\is_resource($this->socket)) {
            \fclose($this->socket);
        }
    }
}
