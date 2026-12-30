<?php

declare(strict_types=1);

namespace Renesans\Dns;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\CancellationToken;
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

    /** @var array<int, array{deferred: Deferred<Message>, timer: Timer, query: Message}> */
    private array $udpPending = [];

    /** @var resource|null */
    private mixed $udpSocket = null;

    private ?StreamWatcher $udpWatcher = null;

    /** @var \SplMinHeap<array{int, int, string}> */
    private \SplMinHeap $cacheHeap;

    private int $cacheSequence = 0;

    private ?string $resolvedAddress = null;

    private string $host;

    private int $port;

    private int $epoch = 0;

    private int $nextExchangeId = 0;

    /** @var array<int, CancellationSource> */
    private array $activeExchanges = [];

    public function __construct(
        string $nameserver,
        ?DnsClientOptions $options = null,
        ?EventLoop $loop = null,
    ) {
        $this->options = $options ?? new DnsClientOptions();
        $this->loop = $loop ?? Loop::get();
        $this->peer = self::parseNameserver($nameserver, $this->options->port);
        [$this->host, $this->port] = self::splitPeerAddress($this->peer);
        $this->cacheHeap = new \SplMinHeap();

        if (self::isIpv4($this->host) || self::isIpv6($this->host)) {
            $this->resolvedAddress = $this->peer;
        }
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
        $this->cacheHeap = new \SplMinHeap();
        $this->cacheSequence = 0;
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
        $this->epoch++;
        $sources = $this->activeExchanges;
        $this->activeExchanges = [];

        foreach ($sources as $source) {
            if (!$source->isCancelled()) {
                $source->cancel(new TransportException('DNS client is closed'));
            }
        }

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
        $this->cacheHeap = new \SplMinHeap();
        $this->cacheSequence = 0;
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

        if ($this->options->randomizeCase) {
            $question = $message->questions[0];
            $message->questions = [new Question($this->randomizeName($question->name), $question->type, $question->class)];
        }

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
        $epoch = $this->epoch;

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
            $response = $this->executeQuery($message, $sharedSocket, $deadline, $epoch);

            if ($epoch !== $this->epoch) {
                throw new TransportException('DNS client is closed');
            }

            if ($this->options->cacheEnabled && $this->options->cacheMaxEntries > 0) {
                $this->storeInCache($cacheKey, clone $response);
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

    private function executeQuery(Message $message, bool $useSharedSocket, ?int $deadline, int $epoch): Message
    {
        $packet = DnsCodec::encode($message);
        $attempts = $this->options->retries + 1;
        $lastError = null;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if ($epoch !== $this->epoch) {
                throw new TransportException('DNS client is closed');
            }

            try {
                $timeout = $this->attemptTimeout($deadline);
            } catch (TimeoutException $error) {
                $lastError = $error;
                break;
            }

            try {
                $response = $useSharedSocket
                    ? $this->exchangeUdpShared($packet, $message, $timeout)
                    : $this->exchangeUdp($packet, $message, $timeout);
            } catch (TimeoutException|TransportException $error) {
                if ($epoch !== $this->epoch) {
                    throw new TransportException('DNS client is closed');
                }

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

                try {
                    return $this->exchangeTcp($packet, $message, $timeout);
                } catch (TimeoutException|TransportException|FormatException $error) {
                    if ($epoch !== $this->epoch) {
                        throw new TransportException('DNS client is closed');
                    }

                    $lastError = $error;
                    continue;
                }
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
        $copy->questions = \array_map(static fn (Question $question): Question => clone $question, $message->questions);
        $copy->answers = \array_map(static fn (ResourceRecord $record): ResourceRecord => clone $record, $message->answers);
        $copy->authorities = \array_map(static fn (ResourceRecord $record): ResourceRecord => clone $record, $message->authorities);
        $copy->additionals = \array_map(static fn (ResourceRecord $record): ResourceRecord => clone $record, $message->additionals);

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

        return self::copyWithId($entry['message'], $entry['message']->id);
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

        $stored = clone $response;
        $this->cache[$key] = ['message' => $stored, 'expiresAt' => $expiresAt];
        $this->cacheHeap->insert([$expiresAt, ++$this->cacheSequence, $key]);

        if ($this->cacheHeap->count() > $this->options->cacheMaxEntries * 4 + 64) {
            $this->rebuildCacheHeap();
        }
    }

    private function rebuildCacheHeap(): void
    {
        $heap = new \SplMinHeap();
        $sequence = 0;

        foreach ($this->cache as $key => $entry) {
            $heap->insert([$entry['expiresAt'], ++$sequence, $key]);
        }

        $this->cacheHeap = $heap;
        $this->cacheSequence = $sequence;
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
        while (!$this->cacheHeap->isEmpty()) {
            $top = $this->cacheHeap->top();
            $key = $top[2];
            $entry = $this->cache[$key] ?? null;

            if ($entry === null || $entry['expiresAt'] !== $top[0]) {
                $this->cacheHeap->extract();
                continue;
            }

            if ($entry['expiresAt'] > $now) {
                break;
            }

            $this->cacheHeap->extract();
            unset($this->cache[$key]);
        }

        while (\count($this->cache) >= $this->options->cacheMaxEntries && !$this->cacheHeap->isEmpty()) {
            $top = $this->cacheHeap->extract();
            $key = $top[2];
            $entry = $this->cache[$key] ?? null;

            if ($entry === null || $entry['expiresAt'] !== $top[0]) {
                continue;
            }

            unset($this->cache[$key]);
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

    private function exchangeUdpShared(string $packet, Message $query, float $timeout): Message
    {
        $id = $query->id;
        $socket = $this->ensureUdpSocket($timeout);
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

        $this->udpPending[$id] = ['deferred' => $deferred, 'timer' => $timer, 'query' => $query];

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
    private function ensureUdpSocket(float $timeout): mixed
    {
        if (\is_resource($this->udpSocket)) {
            return $this->udpSocket;
        }

        $address = $this->resolvePeerAddress($timeout);
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $socket = @\stream_socket_client('udp://' . $address, $errno, $errstr);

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
            $peer = '';
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $raw = @\stream_socket_recvfrom($stream, 65535, 0, $peer);

            if (!\is_string($raw) || $raw === '') {
                return;
            }

            try {
                $response = DnsCodec::decode($raw);
            } catch (\Throwable) {
                continue;
            }

            if (!\is_string($peer) || !$this->isExpectedPeer($peer)) {
                continue;
            }

            $id = $response->id;
            $entry = $this->udpPending[$id] ?? null;

            if ($entry === null) {
                continue;
            }

            if (!$this->matchesQuery($response, $entry['query'])) {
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

    private function exchangeUdp(string $packet, Message $query, float $timeout): Message
    {
        $address = $this->resolvePeerAddress($timeout);
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $socket = @\stream_socket_client('udp://' . $address, $errno, $errstr);

        if (!\is_resource($socket)) {
            throw new TransportException(\sprintf('Unable to open UDP socket: %s', $errstr));
        }

        $exchangeId = ++$this->nextExchangeId;
        $source = new CancellationSource();
        $this->activeExchanges[$exchangeId] = $source;

        try {
            \stream_set_blocking($socket, false);
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($socket, $packet);

            if ($written === false || $written !== \strlen($packet)) {
                throw new TransportException('Failed to send UDP DNS query');
            }

            $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);
            $token = $source->getToken();

            while (true) {
                $remaining = $this->remainingSeconds($deadline);

                if ($remaining <= 0.0) {
                    throw new TimeoutException('DNS UDP response timed out');
                }

                $this->awaitIo($socket, true, $remaining, 'DNS UDP response timed out', $token);
                $peer = '';
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                $raw = @\stream_socket_recvfrom($socket, 65535, 0, $peer);

                if ($raw === false) {
                    throw new TransportException('Failed to receive UDP DNS response');
                }

                if ($raw === '' || !\is_string($peer) || !$this->isExpectedPeer($peer)) {
                    continue;
                }

                try {
                    $response = DnsCodec::decode($raw);
                } catch (FormatException) {
                    continue;
                }

                if (!$this->matchesQuery($response, $query)) {
                    continue;
                }

                return $response;
            }
        } finally {
            unset($this->activeExchanges[$exchangeId]);

            if (\is_resource($socket)) {
                \fclose($socket);
            }
        }
    }

    private function exchangeTcp(string $packet, Message $query, float $timeout): Message
    {
        $address = $this->resolvePeerAddress($timeout);
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $socket = @\stream_socket_client(
            'tcp://' . $address,
            $errno,
            $errstr,
            0,
            \STREAM_CLIENT_CONNECT | \STREAM_CLIENT_ASYNC_CONNECT,
        );

        if (!\is_resource($socket)) {
            throw new TransportException(\sprintf('Unable to open TCP socket: %s', $errstr));
        }

        $exchangeId = ++$this->nextExchangeId;
        $source = new CancellationSource();
        $this->activeExchanges[$exchangeId] = $source;
        $token = $source->getToken();

        try {
            \stream_set_blocking($socket, false);
            $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);
            $remaining = $this->remainingSeconds($deadline);

            if ($remaining <= 0.0) {
                throw new TimeoutException('DNS TCP connection timed out');
            }

            $this->awaitIo($socket, false, $remaining, 'DNS TCP connection timed out', $token);

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (@\stream_socket_get_name($socket, true) === false) {
                throw new TransportException('DNS TCP connection failed');
            }

            $frame = \pack('n', \strlen($packet)) . $packet;
            $this->writeAll($socket, $frame, $deadline, $token);
            $lengthBytes = $this->readExactly($socket, 2, $deadline, $token);
            $unpacked = \unpack('n', $lengthBytes);

            if ($unpacked === false) {
                throw new FormatException('Unable to parse DNS TCP length prefix');
            }

            $responseLength = $unpacked[1];

            if ($responseLength < 12) {
                throw new FormatException('DNS TCP response length is shorter than header');
            }

            $body = $this->readExactly($socket, $responseLength, $deadline, $token);
            $response = DnsCodec::decode($body);

            if (!$this->matchesQuery($response, $query)) {
                throw new TransportException('Invalid DNS TCP response');
            }

            return $response;
        } catch (TimeoutException $error) {
            throw new TransportException('DNS TCP query timed out', 0, $error);
        } finally {
            unset($this->activeExchanges[$exchangeId]);

            if (\is_resource($socket)) {
                \fclose($socket);
            }
        }
    }

    /**
     * @param resource $socket
     */
    private function writeAll(mixed $socket, string $data, int $deadline, ?CancellationToken $token = null): void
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

            $this->awaitIo($socket, false, $remaining, 'DNS TCP write timed out', $token);
        }
    }

    /**
     * @param resource $socket
     */
    private function readExactly(mixed $socket, int $length, int $deadline, ?CancellationToken $token = null): string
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

            $this->awaitIo($socket, true, $remaining, 'DNS TCP response timed out', $token);
        }

        return $buffer;
    }

    /**
     * @param resource $socket
     */
    private function awaitIo(
        mixed $socket,
        bool $readable,
        float $timeout,
        string $message,
        ?CancellationToken $externalToken = null,
    ): void {
        $source = new CancellationSource();
        $timer = $this->loop->delay($timeout, static function () use ($source, $message): void {
            if (!$source->isCancelled()) {
                $source->cancel(new TimeoutException($message));
            }
        });
        $token = $source->getToken();
        $externalId = null;

        if ($externalToken !== null) {
            $externalId = $externalToken->addListener(static function () use ($source, $externalToken): void {
                if (!$source->isCancelled()) {
                    $source->cancel($externalToken->getCancellationError());
                }
            });
        }

        try {
            if ($externalToken !== null && $externalToken->isCancelled()) {
                $source->cancel($externalToken->getCancellationError());
            }

            if ($readable) {
                awaitReadable($socket, $token);
            } else {
                awaitWritable($socket, $token);
            }
        } finally {
            $timer->cancel();

            if ($externalToken !== null && $externalId !== null) {
                $externalToken->removeListener($externalId);
            }
        }
    }

    private function remainingSeconds(int $deadline): float
    {
        return ($deadline - \hrtime(true)) / 1_000_000_000;
    }

    private function resolvePeerAddress(float $timeout): string
    {
        if ($this->resolvedAddress !== null) {
            return $this->resolvedAddress;
        }

        $host = $this->host;
        $timeout = \max(0.001, $timeout);
        $script = <<<'PHP'
$host = $argv[1] ?? '';
$address = '';
if (is_string($host) && $host !== '') {
    $list = gethostbynamel($host);
    if (is_array($list) && isset($list[0])) {
        $address = $list[0];
    }
    if ($address === '') {
        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (is_array($record) && isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $address = $record['ipv6'];
                    break;
                }
            }
        }
    }
}
echo $address;
PHP;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = (static function () use (&$pipes, $descriptors, $host, $script): mixed {
            set_error_handler(static function (): bool {
                return true;
            });

            try {
                return \proc_open([\PHP_BINARY, '-r', $script, $host], $descriptors, $pipes);
            } finally {
                restore_error_handler();
            }
        })();

        if (!\is_resource($process)) {
            throw new TransportException('Unable to resolve nameserver hostname: ' . $host);
        }

        if (isset($pipes[0]) && \is_resource($pipes[0])) {
            \fclose($pipes[0]);
        }

        if (isset($pipes[2]) && \is_resource($pipes[2])) {
            \fclose($pipes[2]);
        }

        $output = $pipes[1] ?? null;
        if (!\is_resource($output)) {
            self::quietInt(fn (): int => \proc_close($process));
            throw new TransportException('Unable to resolve nameserver hostname: ' . $host);
        }

        \stream_set_blocking($output, false);
        $source = new CancellationSource();
        $timer = $this->loop->delay($timeout, static function () use ($source): void {
            if (!$source->isCancelled()) {
                $source->cancel(new TimeoutException('Nameserver hostname resolution timed out'));
            }
        });
        $buffer = '';

        try {
            $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

            while (!\feof($output)) {
                $remaining = $this->remainingSeconds($deadline);

                if ($remaining <= 0.0) {
                    throw new TimeoutException('Nameserver hostname resolution timed out');
                }

                awaitReadable($output, $source->getToken());
                $chunk = self::quietStringOrFalse(fn (): string|false => \fread($output, 8192));

                if ($chunk === false) {
                    break;
                }

                if ($chunk !== '') {
                    $buffer .= $chunk;
                }
            }
        } catch (\Throwable $error) {
            \proc_terminate($process, \defined('SIGKILL') ? \SIGKILL : 9);
            throw new TransportException('Unable to resolve nameserver hostname: ' . $host, 0, $error);
        } finally {
            $timer->cancel();
            self::quietBool(fn (): bool => \fclose($output));
            self::quietInt(fn (): int => \proc_close($process));
        }

        $ip = \trim($buffer);
        if (self::isIpv4($ip)) {
            $this->resolvedAddress = $ip . ':' . $this->port;
        } elseif (self::isIpv6($ip)) {
            $this->resolvedAddress = '[' . $ip . ']:' . $this->port;
        } else {
            throw new TransportException('Unable to resolve nameserver hostname: ' . $host);
        }

        return $this->resolvedAddress;
    }

    private function isExpectedPeer(string $peer): bool
    {
        $expected = $this->resolvedAddress;
        if ($expected === null) {
            return false;
        }

        try {
            [$peerHost, $peerPort] = self::splitPeerAddress($peer);
            [$expectedHost, $expectedPort] = self::splitPeerAddress($expected);
        } catch (\InvalidArgumentException) {
            return false;
        }

        if ($peerPort !== $expectedPort) {
            return false;
        }

        $packedPeer = self::quietStringOrFalse(fn (): string|false => \inet_pton($peerHost));
        $packedExpected = self::quietStringOrFalse(fn (): string|false => \inet_pton($expectedHost));

        if ($packedPeer !== false && $packedExpected !== false) {
            return $packedPeer === $packedExpected;
        }

        return \strcasecmp($peerHost, $expectedHost) === 0;
    }

    private function matchesQuery(Message $response, Message $query): bool
    {
        if (!$response->qr || $response->id !== $query->id || $response->opcode !== $query->opcode) {
            return false;
        }

        if (\count($response->questions) !== \count($query->questions)) {
            return false;
        }

        foreach ($query->questions as $index => $expected) {
            $actual = $response->questions[$index] ?? null;

            if (!$actual instanceof Question) {
                return false;
            }

            if ($actual->type !== $expected->type || $actual->class !== $expected->class) {
                return false;
            }

            if ($this->options->randomizeCase) {
                if ($actual->name->getLabels() !== $expected->name->getLabels()) {
                    return false;
                }
            } elseif (!$actual->name->equals($expected->name)) {
                return false;
            }
        }

        return true;
    }

    private function randomizeName(DnsName $name): DnsName
    {
        $labels = [];

        foreach ($name->getLabels() as $label) {
            $randomized = '';
            $length = \strlen($label);

            for ($i = 0; $i < $length; $i++) {
                $char = $label[$i];
                $lower = \strtolower($char);

                if ($lower >= 'a' && $lower <= 'z' && \random_int(0, 1) === 1) {
                    $randomized .= \strtoupper($char);
                } else {
                    $randomized .= \strtolower($char);
                }
            }

            $labels[] = $randomized;
        }

        return DnsName::fromString(\implode('.', $labels));
    }

    /**
     * @return array{string, int}
     */
    private static function splitPeerAddress(string $address): array
    {
        if (\str_starts_with($address, '[')) {
            $closing = \strpos($address, ']');

            if ($closing === false || !\str_starts_with(\substr($address, $closing), ']:')) {
                throw new \InvalidArgumentException('Invalid peer address');
            }

            $host = \substr($address, 1, $closing - 1);
            $portText = \substr($address, $closing + 2);

            return [$host, self::parsePort($portText)];
        }

        $separator = \strrpos($address, ':');

        if ($separator === false) {
            throw new \InvalidArgumentException('Invalid peer address');
        }

        return [\substr($address, 0, $separator), self::parsePort(\substr($address, $separator + 1))];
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

    private static function quietBool(callable $operation): bool
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return (bool) $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function quietInt(callable $operation): int
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : 0;
        } finally {
            restore_error_handler();
        }
    }

    private static function quietStringOrFalse(callable $operation): string|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_string($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
