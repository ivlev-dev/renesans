<?php

declare(strict_types=1);

namespace Renesans\Dns;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\Dns\Exception\FormatException;
use Renesans\Dns\Exception\TransportException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\StreamWatcher;
use Renesans\EventLoop\Timer;

use function Renesans\Coroutine\await;
use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\awaitWritable;
use function Renesans\Coroutine\timeout as withTimeout;

final class DnsClient
{
    private readonly DnsClientOptions $options;

    private readonly EventLoop $loop;

    private readonly string $peer;

    /** @var array<string, array{message: Message, expiresAt: int}> */
    private array $cache = [];

    /** @var array<string, Deferred<Message>> */
    private array $inFlight = [];

    /** @var array<int, true> */
    private array $inUseIds = [];

    /** @var array<int, array{deferred: Deferred<Message>, timer: Timer}> */
    private array $udpPending = [];

    /** @var resource|null */
    private mixed $udpSocket = null;

    private ?StreamWatcher $udpWatcher = null;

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

    public function clearCache(): void
    {
        $this->cache = [];
    }

    public function getCacheSize(): int
    {
        $now = \hrtime(true);

        foreach ($this->cache as $key => $entry) {
            if ($entry['expiresAt'] <= $now) {
                unset($this->cache[$key]);
            }
        }

        return \count($this->cache);
    }

    public function close(): void
    {
        $this->stopUdpWatcher();

        foreach ($this->udpPending as $id => $entry) {
            unset($this->udpPending[$id]);
            $entry['timer']->cancel();

            if (!$entry['deferred']->isSettled()) {
                $entry['deferred']->reject(new TransportException('DNS client is closed'));
            }
        }

        foreach ($this->inFlight as $key => $deferred) {
            unset($this->inFlight[$key]);

            if (!$deferred->isSettled()) {
                $deferred->reject(new TransportException('DNS client is closed'));
            }
        }

        if (\is_resource($this->udpSocket)) {
            \fclose($this->udpSocket);
        }

        $this->udpSocket = null;
        $this->inUseIds = [];
        $this->cache = [];
    }

    public function __destruct()
    {
        $this->close();
    }

    public function query(
        string $name,
        RecordType|int $type = RecordType::A,
        ?int $id = null,
        ?int $deadline = null,
    ): Message {
        if (Coroutine::getCurrent() === null) {
            throw new \LogicException('DNS query must be executed inside a coroutine');
        }

        $message = Message::query($name, $type, true, $id ?? $this->allocateId());

        if ($this->options->useEdns && $this->options->udpPayloadSize > 512) {
            $message->additionals[] = new ResourceRecord(
                '',
                RecordType::OPT,
                0,
                '',
                $this->options->udpPayloadSize,
            );
        }

        $question = $message->questions[0];
        $cacheKey = \strtolower($question->name->getName()) . '|' . $question->type;

        if ($this->options->cacheEnabled && $this->options->cacheMaxEntries > 0) {
            $cached = $this->lookupCache($cacheKey);

            if ($cached !== null) {
                return self::copyWithId($cached, $message->id);
            }
        }

        $deferred = null;

        if ($this->options->coalesceInFlight) {
            $pending = $this->inFlight[$cacheKey] ?? null;

            if ($pending !== null) {
                if ($deadline === null) {
                    $response = await($pending->getFuture());
                } else {
                    $remaining = ($deadline - \hrtime(true)) / 1_000_000_000;

                    if ($remaining <= 0.0) {
                        throw new TransportException(
                            'DNS query failed: DNS query timed out',
                            0,
                            new TimeoutException('DNS query timed out'),
                        );
                    }

                    try {
                        $response = await(withTimeout(
                            $pending->getFuture(),
                            $remaining,
                            'DNS query timed out',
                        ));
                    } catch (TimeoutException $error) {
                        throw new TransportException('DNS query failed: DNS query timed out', 0, $error);
                    }
                }

                return self::copyWithId($response, $message->id);
            }

            $deferred = new Deferred($this->loop);
            $this->inFlight[$cacheKey] = $deferred;
        }

        $sharedSocket = !isset($this->inUseIds[$message->id]);

        if ($sharedSocket) {
            $this->inUseIds[$message->id] = true;
        }

        try {
            $response = $this->executeQuery($message, $sharedSocket, $deadline);

            if ($this->options->cacheEnabled && $this->options->cacheMaxEntries > 0) {
                $this->storeInCache($cacheKey, $response);
            }

            if ($deferred !== null) {
                $deferred->resolve($response);
            }

            return $response;
        } catch (\Throwable $error) {
            if ($deferred !== null && !$deferred->isSettled()) {
                $deferred->reject($error);
            }

            throw $error;
        } finally {
            if ($sharedSocket) {
                unset($this->inUseIds[$message->id]);
            }

            if ($deferred !== null && ($this->inFlight[$cacheKey] ?? null) === $deferred) {
                unset($this->inFlight[$cacheKey]);
            }
        }
    }

    private function executeQuery(Message $message, bool $useSharedSocket, ?int $deadline): Message
    {
        $packet = DnsCodec::encode($message);
        $attempts = $this->options->retries + 1;
        $lastError = null;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            try {
                $timeout = $this->attemptTimeout($deadline);
            } catch (TimeoutException $error) {
                $lastError = $error;
                break;
            }

            try {
                $response = $useSharedSocket
                    ? $this->exchangeUdpShared($packet, $message->id, $timeout)
                    : $this->exchangeUdp($packet, $message->id, $timeout);
            } catch (TimeoutException|TransportException $error) {
                $lastError = $error;
                continue;
            }

            if ($response->tc && $this->options->tcpFallbackOnTruncated) {
                try {
                    $timeout = $this->attemptTimeout($deadline);
                } catch (TimeoutException $error) {
                    $lastError = $error;
                    break;
                }

                return $this->exchangeTcp($packet, $timeout);
            }

            return $response;
        }

        throw new TransportException(
            'DNS query failed: ' . ($lastError?->getMessage() ?? 'unknown error'),
            0,
            $lastError,
        );
    }

    private function attemptTimeout(?int $deadline): float
    {
        $timeout = $this->options->timeout;

        if ($deadline === null) {
            return $timeout;
        }

        $remaining = ($deadline - \hrtime(true)) / 1_000_000_000;

        if ($remaining <= 0.0) {
            throw new TimeoutException('DNS query timed out');
        }

        return \min($timeout, $remaining);
    }

    private function allocateId(): int
    {
        for ($attempt = 0; $attempt < 1024; $attempt++) {
            $candidate = \random_int(0, 65535);

            if (!isset($this->inUseIds[$candidate])) {
                return $candidate;
            }
        }

        for ($candidate = 0; $candidate <= 65535; $candidate++) {
            if (!isset($this->inUseIds[$candidate])) {
                return $candidate;
            }
        }

        throw new TransportException('No free DNS query IDs are available');
    }

    private static function copyWithId(Message $message, int $id): Message
    {
        $copy = clone $message;
        $copy->id = $id;

        return $copy;
    }

    private function lookupCache(string $key): ?Message
    {
        $entry = $this->cache[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAt'] <= \hrtime(true)) {
            unset($this->cache[$key]);

            return null;
        }

        unset($this->cache[$key]);
        $this->cache[$key] = $entry;

        return $entry['message'];
    }

    private function storeInCache(string $key, Message $response): void
    {
        $ttl = $this->computeCacheTtl($response);

        if ($ttl <= 0.0) {
            return;
        }

        $ttl = \min($ttl, $this->options->cacheMaxTtl);
        $now = \hrtime(true);
        $expiresAt = $now + (int) ($ttl * 1_000_000_000);
        unset($this->cache[$key]);

        if (\count($this->cache) >= $this->options->cacheMaxEntries) {
            $this->evictCache($now);
        }

        $this->cache[$key] = ['message' => $response, 'expiresAt' => $expiresAt];
    }

    private function computeCacheTtl(Message $response): float
    {
        if ($response->rcode === Rcode::NXDOMAIN->value) {
            return $this->negativeTtl($response);
        }

        if ($response->rcode !== Rcode::NOERROR->value) {
            return 0.0;
        }

        $minTtl = null;

        foreach ($response->answers as $record) {
            if ($record->type === RecordType::OPT->value) {
                continue;
            }

            $minTtl = $minTtl === null ? $record->ttl : \min($minTtl, $record->ttl);
        }

        if ($minTtl !== null) {
            return (float) $minTtl;
        }

        return $this->negativeTtl($response);
    }

    private function negativeTtl(Message $response): float
    {
        foreach ($response->authorities as $record) {
            if ($record->type === RecordType::SOA->value && $record->data instanceof SoaRecord) {
                return (float) \min($record->ttl, $record->data->minimum);
            }
        }

        return $this->options->negativeCacheTtl;
    }

    private function evictCache(int $now): void
    {
        foreach ($this->cache as $key => $entry) {
            if ($entry['expiresAt'] <= $now) {
                unset($this->cache[$key]);
            }
        }

        while (\count($this->cache) >= $this->options->cacheMaxEntries) {
            $oldestKey = null;
            $oldestExpiry = null;

            foreach ($this->cache as $key => $entry) {
                if ($oldestExpiry === null || $entry['expiresAt'] < $oldestExpiry) {
                    $oldestKey = $key;
                    $oldestExpiry = $entry['expiresAt'];
                }
            }

            if ($oldestKey === null) {
                break;
            }

            unset($this->cache[$oldestKey]);
        }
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

    private function exchangeUdpShared(string $packet, int $id, float $timeout): Message
    {
        $socket = $this->ensureUdpSocket();
        /** @var Deferred<Message> $deferred */
        $deferred = new Deferred($this->loop);
        $timer = $this->loop->delay($timeout, function () use ($id, $deferred): void {
            $entry = $this->udpPending[$id] ?? null;

            if ($entry === null || $entry['deferred'] !== $deferred) {
                return;
            }

            unset($this->udpPending[$id]);

            if ($this->udpPending === []) {
                $this->stopUdpWatcher();
            }

            if (!$deferred->isSettled()) {
                $deferred->reject(new TimeoutException('DNS UDP response timed out'));
            }
        });

        $this->udpPending[$id] = ['deferred' => $deferred, 'timer' => $timer];

        if ($this->udpWatcher === null) {
            $this->udpWatcher = $this->loop->onReadable($socket, $this->handleUdpReadable(...));
        }

        try {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($socket, $packet);

            if ($written === false || $written !== \strlen($packet)) {
                throw new TransportException('Failed to send UDP DNS query');
            }

            return await($deferred->getFuture());
        } finally {
            if (\array_key_exists($id, $this->udpPending)) {
                $entry = $this->udpPending[$id];

                if ($entry['deferred'] === $deferred) {
                    unset($this->udpPending[$id]);
                    $entry['timer']->cancel();

                    if ($this->udpPending === []) {
                        $this->stopUdpWatcher();
                    }
                }
            }
        }
    }

    /**
     * @return resource
     */
    private function ensureUdpSocket(): mixed
    {
        if (\is_resource($this->udpSocket)) {
            return $this->udpSocket;
        }

        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $socket = @\stream_socket_client('udp://' . $this->peer, $errno, $errstr);

        if (!\is_resource($socket)) {
            throw new TransportException(\sprintf('Unable to open UDP socket: %s', $errstr));
        }

        \stream_set_blocking($socket, false);
        $this->udpSocket = $socket;

        return $socket;
    }

    private function handleUdpReadable(mixed $stream, StreamWatcher $watcher): void
    {
        while (true) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $raw = @\stream_socket_recvfrom($stream, 65535);

            if (!\is_string($raw) || $raw === '') {
                return;
            }

            try {
                $response = DnsCodec::decode($raw);
            } catch (\Throwable) {
                continue;
            }

            if (!$response->qr) {
                continue;
            }

            $id = $response->id;
            $entry = $this->udpPending[$id] ?? null;

            if ($entry === null) {
                continue;
            }

            unset($this->udpPending[$id]);
            $entry['timer']->cancel();

            if ($this->udpPending === []) {
                $this->stopUdpWatcher();
            }

            if (!$entry['deferred']->isSettled()) {
                $entry['deferred']->resolve($response);
            }
        }
    }

    private function stopUdpWatcher(): void
    {
        if ($this->udpWatcher !== null) {
            $this->udpWatcher->cancel();
            $this->udpWatcher = null;
        }
    }

    private function exchangeUdp(string $packet, int $id, float $timeout): Message
    {
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $socket = @\stream_socket_client('udp://' . $this->peer, $errno, $errstr);

        if (!\is_resource($socket)) {
            throw new TransportException(\sprintf('Unable to open UDP socket: %s', $errstr));
        }

        try {
            \stream_set_blocking($socket, false);
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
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
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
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
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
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

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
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
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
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
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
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
        $packed = \inet_pton($host);

        return $packed !== false && \strlen($packed) === 4;
    }

    private static function isIpv6(string $host): bool
    {
        $packed = \inet_pton($host);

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
