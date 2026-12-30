<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests\Support;

use Renesans\Database\Mysql\Internal\PacketCodec;
use Renesans\Database\Mysql\Internal\Protocol;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\StreamWatcher;

final class FakeMysqlServer
{
    /** @var resource */
    private mixed $socket;

    private StreamWatcher $watcher;

    /** @var array<int, array{socket: resource, watcher: ?StreamWatcher, buffer: string, handshakeDone: bool}> */
    private array $clients = [];

    /** @var list<string> */
    public array $commands = [];

    /** @var list<int> */
    public array $closedStatements = [];

    public int $sslRequests = 0;

    public int $acceptedClients = 0;

    public ?string $executeError = null;

    /** @var list<string>|null */
    public ?array $queryResponsePackets = null;

    public bool $deprecateEof = false;

    public float $responseDelay = 0.0;

    public ?int $overrideResponseSequence = null;

    public bool $fullAuthRequired = false;

    public string $authPlugin = 'mysql_native_password';

    private int $nextStatementId = 1;

    /**
     * @param resource $socket
     */
    private function __construct(
        private readonly EventLoop $loop,
        mixed $socket,
        private readonly bool $supportTls,
    ) {
        $this->socket = $socket;
        $this->watcher = $loop->onReadable($socket, function (mixed $server) use ($loop): void {
            while (($client = @\stream_socket_accept($server, 0)) !== false) {
                \stream_set_blocking($client, false);
                $this->acceptedClients++;
                $id = (int) $client;
                $this->clients[$id] = [
                    'socket' => $client,
                    'watcher' => null,
                    'buffer' => '',
                    'handshakeDone' => false,
                ];
                $this->writePacket($client, $this->handshakePayload(), 0);
                $this->clients[$id]['watcher'] = $loop->onReadable($client, function (mixed $stream) use ($id): void {
                    $this->handleReadable($id, $stream);
                });
            }
        });
    }

    public static function start(EventLoop $loop, bool $supportTls = false): self
    {
        $errno = 0;
        $errstr = '';
        $socket = @\stream_socket_server(
            'tcp://127.0.0.1:0',
            $errno,
            $errstr,
            \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN,
        );

        if (!\is_resource($socket)) {
            throw new \RuntimeException(\sprintf('Unable to bind fake MySQL server: %s', $errstr));
        }

        return new self($loop, $socket, $supportTls);
    }

    public function port(): int
    {
        $name = \stream_socket_get_name($this->socket, false);

        if (!\is_string($name)) {
            throw new \RuntimeException('Unable to determine fake MySQL server address');
        }

        $position = \strrpos($name, ':');

        if ($position === false) {
            throw new \RuntimeException('Unable to determine fake MySQL server port');
        }

        return (int) \substr($name, $position + 1);
    }

    public function close(): void
    {
        $this->watcher->cancel();

        foreach ($this->clients as $client) {
            $client['watcher']?->cancel();

            if (\is_resource($client['socket'])) {
                @\fclose($client['socket']);
            }
        }

        $this->clients = [];

        if (\is_resource($this->socket)) {
            @\fclose($this->socket);
        }
    }

    private function handleReadable(int $id, mixed $stream): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }

        $chunk = @\fread($stream, 65536);

        if ($chunk === false || $chunk === '') {
            if ($chunk === false || \feof($stream)) {
                $this->closeClient($id);
            }

            return;
        }

        $this->clients[$id]['buffer'] .= $chunk;

        while (true) {
            $buffer = $this->clients[$id]['buffer'];

            if (\strlen($buffer) < 4) {
                return;
            }

            $length = \ord($buffer[0]) | (\ord($buffer[1]) << 8) | (\ord($buffer[2]) << 16);

            if (\strlen($buffer) < 4 + $length) {
                return;
            }

            $sequence = \ord($buffer[3]);
            $payload = \substr($buffer, 4, $length);
            $this->clients[$id]['buffer'] = \substr($buffer, 4 + $length);

            if ($this->handlePacket($id, $payload, $sequence) === false) {
                return;
            }
        }
    }

    private function handlePacket(int $id, string $payload, int $sequence): bool
    {
        if (!isset($this->clients[$id])) {
            return false;
        }

        if (!$this->clients[$id]['handshakeDone']) {
            if (\strlen($payload) === 32 && $this->supportTls) {
                // SSLRequest received: real TLS upgrade is not implemented by the fake server.
                $this->sslRequests++;
                return true;
            }

            $this->clients[$id]['handshakeDone'] = true;

            if ($this->fullAuthRequired) {
                $this->writePacket(
                    $this->clients[$id]['socket'],
                    "\x01\x04",
                    ($sequence + 1) & 0xFF,
                );

                return true;
            }

            $this->writePacket(
                $this->clients[$id]['socket'],
                "\x00\x00\x00",
                ($sequence + 1) & 0xFF,
            );

            return true;
        }

        $this->commands[] = $payload;

        if ($payload === '') {
            return true;
        }

        $command = \ord($payload[0]);
        $socket = $this->clients[$id]['socket'];

        switch ($command) {
            case Protocol::COM_QUERY:
                $packets = $this->queryResponsePackets;
                $this->queryResponsePackets = null;

                if ($packets === null) {
                    $packets = ["\x00\x01\x00"];
                }

                $writePackets = function () use ($id, $socket, $packets): void {
                    if (!isset($this->clients[$id])) {
                        return;
                    }

                    $responseSequence = $this->overrideResponseSequence ?? 1;

                    foreach ($packets as $responsePayload) {
                        $this->writePacket($socket, $responsePayload, $responseSequence);
                        $responseSequence = ($responseSequence + 1) & 0xFF;
                    }
                };

                if ($this->responseDelay > 0.0) {
                    $this->loop->delay($this->responseDelay, $writePackets);
                    break;
                }

                $writePackets();
                break;
            case Protocol::COM_STMT_PREPARE:
                $statementId = $this->nextStatementId++;
                $response = \chr(0x00)
                    . \pack('V', $statementId)
                    . \pack('v', 0)
                    . \pack('v', 0)
                    . \chr(0x00)
                    . \pack('v', 0);
                $this->writePacket($socket, $response, 1);
                break;
            case Protocol::COM_STMT_EXECUTE:
                if ($this->executeError !== null) {
                    $error = $this->executeError;
                    $this->executeError = null;
                    $this->writePacket($socket, $error, 1);
                    break;
                }

                $this->writePacket($socket, "\x00\x01\x00", 1);
                break;
            case Protocol::COM_STMT_CLOSE:
                if (\strlen($payload) >= 5) {
                    $unpacked = \unpack('Vid', $payload, 1);
                    $this->closedStatements[] = self::unpackOrFail($unpacked)['id'];
                }
                break;
            case Protocol::COM_QUIT:
                $this->closeClient($id);
                return false;
            default:
                $this->writePacket($socket, "\x00\x00\x00", 1);
                break;
        }

        return true;
    }

    private function closeClient(int $id): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }

        $client = $this->clients[$id];
        $this->clients[$id]['watcher']?->cancel();
        unset($this->clients[$id]);

        if (\is_resource($client['socket'])) {
            @\fclose($client['socket']);
        }
    }

    private function writePacket(mixed $stream, string $payload, int $sequence): void
    {
        $frame = PacketCodec::encodeFrame($payload, $sequence);
        $offset = 0;
        $total = \strlen($frame);

        while ($offset < $total) {
            $written = @\fwrite($stream, \substr($frame, $offset));

            if ($written === false || $written === 0) {
                return;
            }

            $offset += $written;
        }
    }

    private function handshakePayload(): string
    {
        $capabilities = Protocol::CLIENT_LONG_PASSWORD
            | Protocol::CLIENT_FOUND_ROWS
            | Protocol::CLIENT_LONG_FLAG
            | Protocol::CLIENT_PROTOCOL_41
            | Protocol::CLIENT_SECURE_CONNECTION
            | Protocol::CLIENT_TRANSACTIONS
            | Protocol::CLIENT_MULTI_RESULTS
            | Protocol::CLIENT_PLUGIN_AUTH
            | Protocol::CLIENT_CONNECT_WITH_DB;

        if ($this->supportTls) {
            $capabilities |= Protocol::CLIENT_SSL;
        }

        if ($this->deprecateEof) {
            $capabilities |= Protocol::CLIENT_DEPRECATE_EOF;
        }

        return "\x0A"
            . "8.0.36-fake\x00"
            . \pack('V', 4242)
            . "12345678"
            . "\x00"
            . \pack('v', $capabilities & 0xFFFF)
            . \chr(Protocol::CHARSET_UTF8MB4)
            . \pack('v', 0x0002)
            . \pack('v', ($capabilities >> 16) & 0xFFFF)
            . \chr(21)
            . \str_repeat("\x00", 10)
            . "abcdefghijkl\x00"
            . $this->authPlugin . "\x00";
    }

    /**
     * @param array<string, int>|false $unpacked
     * @return array<string, int>
     */
    private static function unpackOrFail(array|false $unpacked): array
    {
        if ($unpacked === false) {
            throw new \RuntimeException('Malformed COM_STMT_CLOSE packet');
        }

        return $unpacked;
    }
}
