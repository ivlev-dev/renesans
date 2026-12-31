<?php

declare(strict_types=1);

namespace Renesans\Redis;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Redis\Exception\CommandException;
use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\Exception\CoroutineRequiredException;
use Renesans\Redis\Exception\TimeoutException;
use Renesans\Redis\Internal\IncompleteFrameException;
use Renesans\Redis\Internal\Io;
use Renesans\Redis\Internal\ProtocolException;
use Renesans\Redis\Internal\RespDecoder;
use Renesans\Redis\Internal\RespEncoder;
use Renesans\Redis\Internal\RespError;
use Renesans\Redis\Internal\RespPush;
use Renesans\Redis\Internal\SubscriptionClosedException;
use Renesans\Redis\Internal\TlsConfig;
use Renesans\Redis\Internal\TlsHandshake;

use function Renesans\Coroutine\delay;
use function Renesans\Coroutine\streamIsEof;

final class RedisConnection
{
    private const READ_CHUNK_SIZE = 65536;

    private const WRITE_CHUNK_SIZE = 65536;

    /** @var resource|null */
    private mixed $stream;

    private bool $closed = false;

    private bool $closedByUser = false;

    private bool $subscribed = false;

    private int $protocolVersion = 2;

    /**
     * @var list<string>
     */
    private array $handshakeWarnings = [];

    private RespDecoder $decoder;

    private function __construct(
        mixed $stream,
        private readonly RedisOptions $options,
        private readonly EventLoop $loop,
    ) {
        if (!is_resource($stream)) {
            throw new \InvalidArgumentException('Stream must be a valid resource');
        }

        $this->stream = $stream;
        $this->decoder = new RespDecoder($options->maxResponseBytes);
        stream_set_blocking($this->stream, false);
    }

    public static function connect(RedisOptions $options, ?EventLoop $loop = null): self
    {
        return self::connectWithTimeout($options, $loop, $options->connectTimeout);
    }

    private static function connectWithTimeout(
        RedisOptions $options,
        ?EventLoop $loop,
        float $connectTimeout,
    ): self {
        self::requireCoroutine();
        $loop ??= Coroutine::requireCurrent()->getLoop();
        $deadline = self::deadlineAfter($connectTimeout);
        $tls = TlsConfig::fromOptions($options);
        $host = $options->host;
        $isUnix = \str_starts_with($host, '/') || \str_starts_with($host, 'unix://');

        if ($isUnix) {
            $path = \str_starts_with($host, 'unix://') ? \substr($host, 7) : $host;

            if ($path === '') {
                throw new ConnectionException('Redis Unix socket path must not be empty');
            }

            $address = 'unix://' . $path;
        } else {
            $addressHost = \str_contains($host, ':') && !\str_starts_with($host, '[')
                ? '[' . $host . ']'
                : $host;
            $address = \sprintf('tcp://%s:%d', $addressHost, $options->port);
        }

        $contextOptions = [];

        if (!$isUnix) {
            $contextOptions['socket'] = [
                'tcp_nodelay' => true,
            ];
        }

        if ($tls->isEnabled()) {
            $contextOptions['ssl'] = $tls->contextOptions();
        }

        $context = \stream_context_create($contextOptions);
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $stream = @\stream_socket_client(
            $address,
            $errno,
            $errstr,
            0.0,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            $context,
        );

        if ($stream === false) {
            throw new ConnectionException(
                \sprintf('Failed to connect to Redis at %s: [%d] %s', $address, $errno, $errstr),
            );
        }

        try {
            \stream_set_blocking($stream, false);
            Io::await(false, $stream, $deadline, 'Redis connection timed out');

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (@\stream_socket_get_name($stream, true) === false) {
                throw new ConnectionException(\sprintf('Failed to connect to Redis at %s', $address));
            }

            if ($tls->isEnabled()) {
                TlsHandshake::enable($stream, $tls, $deadline);
            }
        } catch (\Throwable $error) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }

            if ($error instanceof ConnectionException) {
                throw $error;
            }

            throw new ConnectionException('Failed to connect to Redis: ' . $error->getMessage(), 0, $error);
        }

        $connection = new self($stream, $options, $loop);

        try {
            $connection->handshake();
        } catch (\Throwable $error) {
            $connection->closeTransport();

            if ($error instanceof ConnectionException) {
                throw $error;
            }

            throw new ConnectionException('Redis handshake failed: ' . $error->getMessage(), 0, $error);
        }

        return $connection;
    }

    public function command(string $name, mixed ...$args): mixed
    {
        self::requireCoroutine();
        $this->ensureOpen();
        $this->ensureNotSubscribed();
        $deadline = self::deadlineAfter($this->options->commandTimeout);
        $this->writeAll(RespEncoder::encodeCommand($name, $args), $deadline);
        $reply = $this->readReply($deadline);

        if ($reply instanceof RespError) {
            throw $reply->toException();
        }

        return $reply;
    }

    /**
     * @param array<array-key, mixed> $commands
     * @return list<mixed>
     */
    public function pipeline(array $commands): array
    {
        self::requireCoroutine();
        $this->ensureOpen();
        $this->ensureNotSubscribed();

        if ($commands === []) {
            return [];
        }

        $payload = '';
        $count = 0;

        foreach ($commands as $command) {
            $payload .= $this->encodeCommandList($command);
            $count++;
        }

        $deadline = self::deadlineAfter($this->options->commandTimeout);
        $this->writeAll($payload, $deadline);
        $results = [];

        for ($index = 0; $index < $count; $index++) {
            $reply = $this->readReply($deadline);
            $results[] = $reply instanceof RespError ? $reply->toException() : $reply;
        }

        return $results;
    }

    /**
     * @param callable(RedisTransaction): void $callback
     * @return list<mixed>
     */
    public function multi(callable $callback): array
    {
        self::requireCoroutine();
        $this->ensureOpen();
        $this->ensureNotSubscribed();
        $deadline = self::deadlineAfter($this->options->commandTimeout);
        $this->writeAll(RespEncoder::encodeCommand('MULTI'), $deadline);
        $reply = $this->readReply($deadline);

        if ($reply instanceof RespError) {
            throw $reply->toException();
        }

        $transaction = new RedisTransaction();

        try {
            $callback($transaction);
        } catch (\Throwable $error) {
            try {
                $discardDeadline = self::deadlineAfter($this->options->commandTimeout);
                $this->writeAll(RespEncoder::encodeCommand('DISCARD'), $discardDeadline);
                $this->readReply($discardDeadline);
            } catch (\Throwable) {
                $this->closeTransport();
            }

            throw $error;
        }

        $commands = $transaction->commands();
        $payload = '';

        foreach ($commands as $command) {
            $payload .= RespEncoder::encodeCommandList($command);
        }

        $payload .= RespEncoder::encodeCommand('EXEC');
        $this->writeAll($payload, $deadline);

        foreach ($commands as $ignored) {
            $this->readReply($deadline);
        }

        $reply = $this->readReply($deadline);

        if ($reply instanceof RespError) {
            throw $reply->toException();
        }

        if ($reply === null) {
            return [];
        }

        if (!is_array($reply)) {
            throw new ConnectionException('Unexpected EXEC reply from Redis');
        }

        $results = [];

        foreach ($reply as $item) {
            $results[] = $item instanceof RespError ? $item->toException() : $item;
        }

        return $results;
    }

    /**
     * @param array<array-key, mixed> $channels
     * @param callable(string, string): mixed $callback
     * @param array<array-key, mixed> $patterns
     */
    public function subscribe(array $channels, callable $callback, array $patterns = []): void
    {
        self::requireCoroutine();
        $this->ensureOpen();
        $channelNames = self::normalizeSubscriptionTargets($channels, 'Redis channel names');
        $patternNames = self::normalizeSubscriptionTargets($patterns, 'Redis pattern names');

        if ($channelNames === [] && $patternNames === []) {
            throw new \InvalidArgumentException('At least one Redis channel or pattern must be provided');
        }

        $this->subscribed = true;

        try {
            $this->sendSubscriptions($channelNames, $patternNames);
        } catch (ConnectionException $error) {
            if (self::isCancellation($error)) {
                return;
            }

            try {
                $this->ensureSubscriptionNotClosed();
            } catch (SubscriptionClosedException) {
                return;
            }

            if (!$this->reconnectAndResubscribe($channelNames, $patternNames, $error)) {
                return;
            }
        }

        while (true) {
            if ($this->isClosed()) {
                return;
            }

            try {
                $frame = $this->readFrame(null);
            } catch (ConnectionException $error) {
                if (self::isCancellation($error)) {
                    return;
                }

                try {
                    $this->ensureSubscriptionNotClosed();
                } catch (SubscriptionClosedException) {
                    return;
                }

                if (!$this->reconnectAndResubscribe($channelNames, $patternNames, $error)) {
                    return;
                }

                continue;
            }

            if ($frame instanceof RespError) {
                throw $frame->toException();
            }

            if ($frame instanceof RespPush) {
                $frame = $frame->items;
            }

            if (!is_array($frame) || $frame === []) {
                continue;
            }

            $kind = $frame[0] ?? null;

            if (!is_string($kind)) {
                continue;
            }

            $kind = strtolower($kind);

            if ($kind === 'message' && isset($frame[1], $frame[2])) {
                $result = $callback((string) $frame[1], (string) $frame[2]);

                if ($result === false) {
                    return;
                }
            } elseif ($kind === 'pmessage' && isset($frame[1], $frame[2], $frame[3])) {
                $result = $callback((string) $frame[2], (string) $frame[3]);

                if ($result === false) {
                    return;
                }
            }
        }
    }

    public function close(): void
    {
        $this->closedByUser = true;

        if ($this->closed && !is_resource($this->stream)) {
            return;
        }

        $this->closeTransport();
    }

    public function isClosed(): bool
    {
        return $this->closed || !is_resource($this->stream);
    }

    public function isSubscribed(): bool
    {
        return $this->subscribed;
    }

    public function getProtocolVersion(): int
    {
        return $this->protocolVersion;
    }

    /**
     * @return list<string>
     */
    public function getHandshakeWarnings(): array
    {
        return $this->handshakeWarnings;
    }

    /**
     * @param array<array-key, mixed> $targets
     * @return list<string>
     */
    private static function normalizeSubscriptionTargets(array $targets, string $label): array
    {
        $normalized = [];

        foreach ($targets as $target) {
            if (!is_string($target) || $target === '') {
                throw new \InvalidArgumentException($label . ' must be non-empty strings');
            }

            $normalized[] = $target;
        }

        return $normalized;
    }

    /**
     * @param list<string> $channels
     * @param list<string> $patterns
     */
    private function sendSubscriptions(array $channels, array $patterns): void
    {
        if ($channels !== []) {
            $this->writeAll(RespEncoder::encodeCommand('SUBSCRIBE', $channels), null);
        }

        if ($patterns !== []) {
            $this->writeAll(RespEncoder::encodeCommand('PSUBSCRIBE', $patterns), null);
        }
    }

    /**
     * @param list<string> $channels
     * @param list<string> $patterns
     */
    private function reconnectAndResubscribe(
        array $channels,
        array $patterns,
        ConnectionException $lastError,
    ): bool {
        $deadline = self::deadlineAfter($this->options->subscribeReconnectTimeout);
        $delaySeconds = $this->options->subscribeReconnectInitialDelay;
        $maxDelaySeconds = $this->options->subscribeReconnectMaxDelay;

        while (true) {
            $remaining = ($deadline - hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0.0) {
                throw $this->reconnectTimeoutException($lastError);
            }

            $connectTimeout = min($this->options->connectTimeout, $remaining);

            try {
                $this->ensureSubscriptionNotClosed();
                $replacement = self::connectWithTimeout($this->options, $this->loop, $connectTimeout);

                try {
                    $this->ensureSubscriptionNotClosed();
                } catch (SubscriptionClosedException) {
                    $replacement->closeTransport();

                    return false;
                }

                $this->adoptConnection($replacement);
                $this->sendSubscriptions($channels, $patterns);

                return true;
            } catch (SubscriptionClosedException) {
                return false;
            } catch (ConnectionException $error) {
                if (self::isCancellation($error)) {
                    return false;
                }

                try {
                    $this->ensureSubscriptionNotClosed();
                } catch (SubscriptionClosedException) {
                    $this->closeTransport();

                    return false;
                }

                $lastError = $error;
                $this->closeTransport();
            }

            $remaining = ($deadline - hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0.0) {
                throw $this->reconnectTimeoutException($lastError);
            }

            $sleep = min($delaySeconds, $remaining);

            try {
                delay($sleep);
                $this->ensureSubscriptionNotClosed();
            } catch (OperationCancelledException) {
                return false;
            } catch (SubscriptionClosedException) {
                return false;
            }

            $delaySeconds = min($maxDelaySeconds, $delaySeconds * 2.0);
        }
    }

    private function adoptConnection(self $replacement): void
    {
        $stream = $replacement->stream;

        if (!is_resource($stream)) {
            throw new ConnectionException('Redis reconnect did not establish a stream');
        }

        $decoder = $replacement->decoder;
        $protocolVersion = $replacement->protocolVersion;
        $warnings = $replacement->handshakeWarnings;
        $replacement->stream = null;
        $replacement->closed = true;
        $replacement->closedByUser = true;
        $this->closeTransport();
        $this->stream = $stream;
        $this->decoder = $decoder;
        $this->closed = false;
        $this->closedByUser = false;
        $this->protocolVersion = $protocolVersion;

        foreach ($warnings as $warning) {
            $this->handshakeWarnings[] = $warning;
        }
    }

    private function ensureSubscriptionNotClosed(): void
    {
        if ($this->closedByUser) {
            throw new SubscriptionClosedException('Redis subscription closed by user');
        }
    }

    private function closeTransport(): void
    {
        $this->closed = true;
        $this->decoder->reset();
        $stream = $this->stream;
        $this->stream = null;

        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    private function reconnectTimeoutException(ConnectionException $lastError): ConnectionException
    {
        return new ConnectionException(
            \sprintf(
                'Redis subscribe reconnect timed out after %.3f seconds',
                $this->options->subscribeReconnectTimeout,
            ),
            0,
            $lastError,
        );
    }

    private static function isCancellation(ConnectionException $error): bool
    {
        $previous = $error->getPrevious();

        while ($previous !== null) {
            if ($previous instanceof OperationCancelledException) {
                return true;
            }

            $previous = $previous->getPrevious();
        }

        return false;
    }

    private function handshake(): void
    {
        $credentialsProvided = ($this->options->password !== null && $this->options->password !== '')
            || ($this->options->username !== null && $this->options->username !== '');

        if ($credentialsProvided) {
            try {
                if ($this->options->username !== null && $this->options->username !== '') {
                    $this->command('AUTH', $this->options->username, $this->options->password ?? '');
                } else {
                    $this->command('AUTH', $this->options->password ?? '');
                }
            } catch (CommandException $error) {
                throw new ConnectionException('Redis authentication failed: ' . $error->getMessage(), 0, $error);
            }
        }

        $this->protocolVersion = 2;

        try {
            $this->command('HELLO', 3);
            $this->protocolVersion = 3;
        } catch (CommandException $error) {
            $errorType = \strtoupper($error->errorType);

            if ($errorType === 'NOAUTH' || $errorType === 'WRONGPASS') {
                throw new ConnectionException('Redis authentication failed: ' . $error->getMessage(), 0, $error);
            }

            $this->handshakeWarnings[] = 'HELLO 3 failed, falling back to RESP2: ' . $error->getMessage();
        }

        if ($this->options->database !== 0) {
            try {
                $this->command('SELECT', $this->options->database);
            } catch (CommandException $error) {
                throw new ConnectionException('Redis SELECT failed: ' . $error->getMessage(), 0, $error);
            }
        }

        try {
            $this->command('CLIENT', 'SETNAME', $this->options->clientName);
        } catch (CommandException $error) {
            $this->handshakeWarnings[] = 'CLIENT SETNAME failed: ' . $error->getMessage();
        } catch (ConnectionException $error) {
            if ($error instanceof TimeoutException || $this->isClosed()) {
                throw $error;
            }

            $this->handshakeWarnings[] = 'CLIENT SETNAME failed: ' . $error->getMessage();
        }
    }

    /**
     * @param mixed $command
     */
    private function encodeCommandList(mixed $command): string
    {
        if (!is_array($command) || $command === [] || !array_is_list($command)) {
            throw new \InvalidArgumentException('Pipeline command must be a non-empty list of arguments');
        }

        return RespEncoder::encodeCommandList($command);
    }

    private function readReply(int $deadline): mixed
    {
        while (true) {
            $value = $this->readFrame($deadline);

            if ($value instanceof RespPush) {
                continue;
            }

            return $value;
        }
    }

    private function readFrame(?int $deadline): mixed
    {
        while (true) {
            if ($this->isClosed()) {
                throw new ConnectionException('Redis connection is closed');
            }

            try {
                return $this->decoder->read();
            } catch (IncompleteFrameException) {
                $this->fill($deadline);
            } catch (ProtocolException $error) {
                $this->closeTransport();

                throw new ConnectionException('Invalid RESP frame: ' . $error->getMessage(), 0, $error);
            }
        }
    }

    private function fill(?int $deadline): void
    {
        while (true) {
            if ($this->closed) {
                throw new ConnectionException('Redis connection is closed');
            }

            $stream = $this->stream;

            if (!is_resource($stream)) {
                $this->closed = true;

                throw new ConnectionException('Redis connection is closed');
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @fread($stream, self::READ_CHUNK_SIZE);

            if ($chunk === false) {
                $this->closeTransport();

                throw new ConnectionException('Failed to read from Redis connection');
            }

            if ($chunk !== '') {
                $this->decoder->append($chunk);

                return;
            }

            if (streamIsEof($stream)) {
                $this->closeTransport();

                throw new ConnectionException('Redis connection closed by peer');
            }

            try {
                Io::await(true, $stream, $deadline, 'Redis read timed out');
            } catch (TimeoutException $error) {
                $this->closeTransport();
                throw $error;
            } catch (ConnectionException $error) {
                $this->closeTransport();
                throw $error;
            }
        }
    }

    private function writeAll(string $data, ?int $deadline): void
    {
        $total = strlen($data);

        if ($total === 0) {
            return;
        }

        $offset = 0;

        while ($offset < $total) {
            if ($this->closed) {
                throw new ConnectionException('Redis connection is closed');
            }

            $stream = $this->stream;

            if (!is_resource($stream)) {
                $this->closed = true;

                throw new ConnectionException('Redis connection is closed');
            }

            $chunk = $offset === 0 ? $data : substr($data, $offset, self::WRITE_CHUNK_SIZE);
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @fwrite($stream, $chunk);

            if ($written === false) {
                $this->closeTransport();

                throw new ConnectionException('Failed to write to Redis connection');
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            if (feof($stream)) {
                $this->closeTransport();

                throw new ConnectionException('Redis connection closed by peer');
            }

            try {
                Io::await(false, $stream, $deadline, 'Redis write timed out');
            } catch (TimeoutException $error) {
                $this->closeTransport();
                throw $error;
            } catch (ConnectionException $error) {
                $this->closeTransport();
                throw $error;
            }
        }
    }

    private function ensureOpen(): void
    {
        if ($this->isClosed()) {
            throw new ConnectionException('Redis connection is closed');
        }
    }

    private function ensureNotSubscribed(): void
    {
        if ($this->subscribed) {
            throw new ConnectionException('Redis connection is in subscribe mode');
        }
    }

    private static function requireCoroutine(): void
    {
        if (Coroutine::getCurrent() === null) {
            throw new CoroutineRequiredException('Redis connection operations must be called inside a coroutine');
        }
    }

    private static function deadlineAfter(float $seconds): int
    {
        return hrtime(true) + (int) ($seconds * 1_000_000_000);
    }
}
