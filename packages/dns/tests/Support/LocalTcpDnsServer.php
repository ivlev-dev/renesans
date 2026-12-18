<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests\Support;

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\StreamWatcher;

final class LocalTcpDnsServer
{
    /** @var resource */
    private mixed $socket;

    private StreamWatcher $watcher;

    /** @var array<int, array{socket: resource, watcher: StreamWatcher, buffer: string}> */
    private array $clients = [];

    /**
     * @param \Closure(string): ?string $handler
     */
    private function __construct(
        EventLoop $loop,
        mixed $socket,
        private readonly \Closure $handler,
    ) {
        $this->socket = $socket;
        $this->watcher = $loop->onReadable($socket, function (mixed $server) use ($loop): void {
            while (($client = @\stream_socket_accept($server, 0)) !== false) {
                \stream_set_blocking($client, false);
                $id = (int) $client;
                $this->clients[$id] = [
                    'socket' => $client,
                    'watcher' => $loop->onReadable($client, function (mixed $stream) use ($id): void {
                        $this->handleClient($id, $stream);
                    }),
                    'buffer' => '',
                ];
            }
        });
    }

    /**
     * @param \Closure(string): ?string $handler
     */
    public static function start(
        EventLoop $loop,
        \Closure $handler,
        string $host = '127.0.0.1',
        int $port = 0,
    ): self {
        $address = match ($host) {
            '::1' => 'tcp://[::1]:' . $port,
            default => 'tcp://' . $host . ':' . $port,
        };
        $errno = 0;
        $errstr = '';
        $socket = @\stream_socket_server($address, $errno, $errstr, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN);

        if (!\is_resource($socket)) {
            throw new \RuntimeException(\sprintf('Unable to bind TCP server: %s', $errstr));
        }

        return new self($loop, $socket, $handler);
    }

    public function peerAddress(): string
    {
        $name = \stream_socket_get_name($this->socket, false);

        if (!\is_string($name)) {
            throw new \RuntimeException('Unable to determine TCP server address');
        }

        return $name;
    }

    public function port(): int
    {
        $name = $this->peerAddress();
        $position = \strrpos($name, ':');

        if ($position === false) {
            throw new \RuntimeException('Unable to determine TCP server port');
        }

        return (int) \substr($name, $position + 1);
    }

    public function close(): void
    {
        $this->watcher->cancel();

        foreach ($this->clients as $client) {
            $client['watcher']->cancel();

            if (\is_resource($client['socket'])) {
                \fclose($client['socket']);
            }
        }

        $this->clients = [];

        if (\is_resource($this->socket)) {
            \fclose($this->socket);
        }
    }

    private function handleClient(int $id, mixed $stream): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }

        $chunk = @\fread($stream, 65535);

        if ($chunk === false || $chunk === '') {
            if (\feof($stream)) {
                $this->closeClient($id);
            }

            return;
        }

        $this->clients[$id]['buffer'] .= $chunk;

        while (true) {
            $buffer = $this->clients[$id]['buffer'];

            if (\strlen($buffer) < 2) {
                return;
            }

            $unpacked = \unpack('n', \substr($buffer, 0, 2));

            if ($unpacked === false) {
                $this->closeClient($id);
                return;
            }

            $length = $unpacked[1];

            if (\strlen($buffer) < 2 + $length) {
                return;
            }

            $request = \substr($buffer, 2, $length);
            $this->clients[$id]['buffer'] = \substr($buffer, 2 + $length);
            $response = ($this->handler)($request);

            if (!\is_string($response)) {
                return;
            }

            $frame = \pack('n', \strlen($response)) . $response;

            if (!isset($this->clients[$id]) || !\is_resource($stream)) {
                return;
            }

            @\fwrite($stream, $frame);
        }
    }

    private function closeClient(int $id): void
    {
        $client = $this->clients[$id] ?? null;

        if ($client === null) {
            return;
        }

        unset($this->clients[$id]);
        $client['watcher']->cancel();

        if (\is_resource($client['socket'])) {
            \fclose($client['socket']);
        }
    }
}
