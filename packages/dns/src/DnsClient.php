<?php

declare(strict_types=1);

namespace Renesans\Dns;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\Dns\Exception\FormatException;
use Renesans\Dns\Exception\TransportException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\awaitWritable;

final class DnsClient
{
    private readonly DnsClientOptions $options;

    private readonly EventLoop $loop;

    private readonly string $peer;

    public function __construct(
        string $nameserver,
        ?DnsClientOptions $options = null,
        ?EventLoop $loop = null,
    ) {
        $this->options = $options ?? new DnsClientOptions();
        $this->loop = $loop ?? Loop::get();
        $this->peer = self::parseNameserver($nameserver, $this->options->port);
    }

    public function getOptions(): DnsClientOptions
    {
        return $this->options;
    }

    public function getNameserver(): string
    {
        return $this->peer;
    }

    public function query(string $name, RecordType|int $type = RecordType::A, ?int $id = null): Message
    {
        if (Coroutine::getCurrent() === null) {
            throw new \LogicException('DNS query must be executed inside a coroutine');
        }

        $message = Message::query($name, $type, true, $id);

        if ($this->options->useEdns && $this->options->udpPayloadSize > 512) {
            $message->additionals[] = new ResourceRecord(
                '',
                RecordType::OPT,
                0,
                '',
                $this->options->udpPayloadSize,
            );
        }

        $packet = DnsCodec::encode($message);
        $attempts = $this->options->retries + 1;
        $lastError = null;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            try {
                $response = $this->exchangeUdp($packet, $message->id, $this->options->timeout);
            } catch (TimeoutException|TransportException $error) {
                $lastError = $error;
                continue;
            }

            if ($response->tc && $this->options->tcpFallbackOnTruncated) {
                return $this->exchangeTcp($packet, $this->options->timeout);
            }

            return $response;
        }

        throw new TransportException(
            'DNS query failed: ' . ($lastError?->getMessage() ?? 'unknown error'),
            0,
            $lastError,
        );
    }

    /**
     * @return list<string>
     */
    public function resolve(string $name, RecordType|int $type = RecordType::A): array
    {
        $response = $this->query($name, $type);
        $addresses = [];

        foreach ($response->answers as $record) {
            if (
                ($record->type === RecordType::A->value || $record->type === RecordType::AAAA->value)
                && \is_string($record->data)
            ) {
                $addresses[] = $record->data;
            }
        }

        return $addresses;
    }

    private function exchangeUdp(string $packet, int $id, float $timeout): Message
    {
        $errno = 0;
        $errstr = '';
        $socket = @\stream_socket_client('udp://' . $this->peer, $errno, $errstr);

        if (!\is_resource($socket)) {
            throw new TransportException(\sprintf('Unable to open UDP socket: %s', $errstr));
        }

        try {
            \stream_set_blocking($socket, false);
            $written = @\fwrite($socket, $packet);

            if ($written === false || $written !== \strlen($packet)) {
                throw new TransportException('Failed to send UDP DNS query');
            }

            $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

            while (true) {
                $remaining = $this->remainingSeconds($deadline);

                if ($remaining <= 0.0) {
                    throw new TimeoutException('DNS UDP response timed out');
                }

                $this->awaitIo($socket, true, $remaining, 'DNS UDP response timed out');
                $raw = @\stream_socket_recvfrom($socket, 65535);

                if ($raw === false) {
                    throw new TransportException('Failed to receive UDP DNS response');
                }

                if ($raw === '') {
                    continue;
                }

                $response = DnsCodec::decode($raw);

                if ($response->id !== $id || !$response->qr) {
                    continue;
                }

                return $response;
            }
        } finally {
            if (\is_resource($socket)) {
                \fclose($socket);
            }
        }
    }

    private function exchangeTcp(string $packet, float $timeout): Message
    {
        $errno = 0;
        $errstr = '';
        $socket = @\stream_socket_client(
            'tcp://' . $this->peer,
            $errno,
            $errstr,
            0,
            \STREAM_CLIENT_CONNECT | \STREAM_CLIENT_ASYNC_CONNECT,
        );

        if (!\is_resource($socket)) {
            throw new TransportException(\sprintf('Unable to open TCP socket: %s', $errstr));
        }

        try {
            \stream_set_blocking($socket, false);
            $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);
            $remaining = $this->remainingSeconds($deadline);

            if ($remaining <= 0.0) {
                throw new TimeoutException('DNS TCP connection timed out');
            }

            $this->awaitIo($socket, false, $remaining, 'DNS TCP connection timed out');

            if (@\stream_socket_get_name($socket, true) === false) {
                throw new TransportException('DNS TCP connection failed');
            }

            $frame = \pack('n', \strlen($packet)) . $packet;
            $this->writeAll($socket, $frame, $deadline);
            $lengthBytes = $this->readExactly($socket, 2, $deadline);
            $unpacked = \unpack('n', $lengthBytes);

            if ($unpacked === false) {
                throw new FormatException('Unable to parse DNS TCP length prefix');
            }

            $responseLength = $unpacked[1];

            if ($responseLength < 12) {
                throw new FormatException('DNS TCP response length is shorter than header');
            }

            $body = $this->readExactly($socket, $responseLength, $deadline);

            return DnsCodec::decode($body);
        } catch (TimeoutException $error) {
            throw new TransportException('DNS TCP query timed out', 0, $error);
        } finally {
            if (\is_resource($socket)) {
                \fclose($socket);
            }
        }
    }

    /**
     * @param resource $socket
     */
    private function writeAll(mixed $socket, string $data, int $deadline): void
    {
        $total = \strlen($data);
        $written = 0;

        while ($written < $total) {
            $chunk = @\fwrite($socket, \substr($data, $written));

            if ($chunk === false) {
                throw new TransportException('Failed to write DNS TCP request');
            }

            if ($chunk > 0) {
                $written += $chunk;
                continue;
            }

            if (\feof($socket)) {
                throw new TransportException('DNS TCP connection closed while writing');
            }

            $remaining = $this->remainingSeconds($deadline);

            if ($remaining <= 0.0) {
                throw new TimeoutException('DNS TCP write timed out');
            }

            $this->awaitIo($socket, false, $remaining, 'DNS TCP write timed out');
        }
    }

    /**
     * @param resource $socket
     */
    private function readExactly(mixed $socket, int $length, int $deadline): string
    {
        $buffer = '';

        while (\strlen($buffer) < $length) {
            $chunk = @\fread($socket, max(1, $length - \strlen($buffer)));

            if ($chunk === false) {
                throw new TransportException('Failed to read DNS TCP response');
            }

            if ($chunk !== '') {
                $buffer .= $chunk;
                continue;
            }

            if (\feof($socket)) {
                throw new TransportException('DNS TCP connection closed before response completed');
            }

            $remaining = $this->remainingSeconds($deadline);

            if ($remaining <= 0.0) {
                throw new TimeoutException('DNS TCP response timed out');
            }

            $this->awaitIo($socket, true, $remaining, 'DNS TCP response timed out');
        }

        return $buffer;
    }

    /**
     * @param resource $socket
     */
    private function awaitIo(mixed $socket, bool $readable, float $timeout, string $message): void
    {
        $source = new CancellationSource();
        $timer = $this->loop->delay($timeout, static function () use ($source, $message): void {
            $source->cancel(new TimeoutException($message));
        });

        try {
            $token = $source->getToken();

            if ($readable) {
                awaitReadable($socket, $token);
            } else {
                awaitWritable($socket, $token);
            }
        } finally {
            $timer->cancel();
        }
    }

    private function remainingSeconds(int $deadline): float
    {
        return ($deadline - \hrtime(true)) / 1_000_000_000;
    }

    private static function parseNameserver(string $nameserver, int $defaultPort): string
    {
        $nameserver = \trim($nameserver);

        if ($nameserver === '') {
            throw new \InvalidArgumentException('Nameserver must not be empty');
        }

        if (\str_starts_with($nameserver, '[')) {
            if (!\preg_match('/^\[([^\]]+)\](?::([0-9]+))?$/', $nameserver, $matches)) {
                throw new \InvalidArgumentException('Invalid bracketed IPv6 nameserver');
            }

            $host = $matches[1];
            $port = isset($matches[2]) ? self::parsePort($matches[2]) : $defaultPort;
            self::assertIpv6($host);

            return '[' . $host . ']:' . $port;
        }

        $colonCount = \substr_count($nameserver, ':');

        if ($colonCount > 1) {
            self::assertIpv6($nameserver);

            return '[' . $nameserver . ']:' . $defaultPort;
        }

        if ($colonCount === 1) {
            [$host, $portText] = \explode(':', $nameserver, 2);
            $port = self::parsePort($portText);

            if (!self::isIpv4($host) && !self::isHostname($host)) {
                throw new \InvalidArgumentException('Invalid nameserver host');
            }

            return $host . ':' . $port;
        }

        if (!self::isIpv4($nameserver) && !self::isHostname($nameserver)) {
            throw new \InvalidArgumentException('Invalid nameserver host');
        }

        return $nameserver . ':' . $defaultPort;
    }

    private static function parsePort(string $port): int
    {
        if (!\preg_match('/^[0-9]+$/', $port)) {
            throw new \InvalidArgumentException('Invalid nameserver port');
        }

        $value = (int) $port;

        if ($value < 1 || $value > 65535) {
            throw new \InvalidArgumentException('Nameserver port must be between 1 and 65535');
        }

        return $value;
    }

    private static function assertIpv6(string $host): void
    {
        if (!self::isIpv6($host)) {
            throw new \InvalidArgumentException('Invalid IPv6 nameserver address');
        }
    }

    private static function isIpv4(string $host): bool
    {
        $packed = @\inet_pton($host);

        return $packed !== false && \strlen($packed) === 4;
    }

    private static function isIpv6(string $host): bool
    {
        $packed = @\inet_pton($host);

        return $packed !== false && \strlen($packed) === 16;
    }

    private static function isHostname(string $host): bool
    {
        if ($host === '' || \strlen($host) > 255) {
            return false;
        }

        if (\preg_match('/^[0-9.]+$/', $host) === 1) {
            return false;
        }

        $trimmed = \str_ends_with($host, '.') ? \substr($host, 0, -1) : $host;

        if ($trimmed === '') {
            return false;
        }

        foreach (\explode('.', $trimmed) as $label) {
            $length = \strlen($label);

            if ($length < 1 || $length > 63) {
                return false;
            }

            if (!\preg_match('/^[A-Za-z0-9_](?:[A-Za-z0-9_-]*[A-Za-z0-9_])?$/', $label)) {
                return false;
            }
        }

        return true;
    }
}
