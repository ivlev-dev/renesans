<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use InvalidArgumentException;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Settings;
use Renesans\Server\Connection;

/**
 * Coroutine/EventLoop server-side entry point for WebTransport over HTTP/2
 * built on Renesans\Server\Connection.
 *
 * Usage with TcpServer:
 *
 *     $wt = new Http2WebTransportServer($settings);
 *     $wt->onConnectRequest(function (int $streamId, array $headers, Http2WebTransportAdapter $adapter): void {
 *         $session = $adapter->acceptSession($streamId);
 *         $session->onDatagram(static function (string $payload) use ($session): void {
 *             $session->sendDatagram('echo:' . $payload);
 *         });
 *     });
 *     $tcp = new TcpServer('127.0.0.1:0', null, $loop);
 *     $tcp->onConnection(static function (Connection $connection) use ($wt): void {
 *         $wt->serve($connection);
 *     });
 *
 * serve() must run inside a coroutine (TcpServer invokes its onConnection
 * handlers inside Coroutine::createOn()) and blocks cooperatively until the
 * connection is closed or reaches EOF.
 *
 * It can also be attached directly to HttpServer HTTP/2 connections, where the
 * HTTP/2 preface was already consumed by HttpServer and $initialData contains
 * the bytes buffered after it:
 *
 *     $http = new HttpServer('127.0.0.1:0');
 *     $http->onWebTransport(static function (Connection $connection, string $initialData) use ($wt): void {
 *         $wt->serve($connection, $initialData);
 *     });
 *
 * Passing $initialData (even empty) tells serve()/attach() that the client
 * connection preface was already consumed and must be replayed to the HTTP/2
 * layer; calling serve($connection) without it keeps the raw preamble mode.
 */
final class Http2WebTransportServer
{
    /**
     * @var list<callable(int, list<array{0: string, 1: string}>, Http2WebTransportAdapter): void>
     */
    private array $connectListeners = [];

    /**
     * @var array<int, array{connection: Connection, adapter: Http2WebTransportAdapter}>
     */
    private array $attachments = [];

    /** @var (\Closure(ByteTransport, bool): Http2Connection)|null */
    private readonly ?\Closure $connectionFactory;

    private readonly int $maxSessions;

    /** @var positive-int */
    private readonly int $readChunkSize;

    private readonly int $maxHeaderBytes;

    private readonly int $maxHeaderCount;

    private readonly int $maxContinuationFrames;

    /** @var array<int, int> */
    private readonly array $extraSettings;

    /**
     * @param Settings|null $localSettings HTTP/2 SETTINGS advertised by the server
     * @param int $maxSessions Maximum concurrent WebTransport sessions per connection
     * @param int $readChunkSize Maximum bytes returned by one Connection::read() call (positive)
     * @param int $maxHeaderBytes Maximum decoded header list size accepted by the HTTP/2 layer
     * @param int $maxHeaderCount Maximum header pairs accepted by the HTTP/2 layer
     * @param int $maxContinuationFrames Maximum CONTINUATION frames per HEADERS block
     * @param (callable(ByteTransport, bool): Http2Connection)|null $connectionFactory
     *        Optional hook to construct Http2Connection with transport-specific
     *        extensions (for example additional SETTINGS parameters).
     * @param array<int, int> $extraSettings Optional overrides for the advertised
     *        WebTransport SETTINGS (initial flow-control limits and support flags).
     *        By default the server advertises WT_ENABLED,
     *        ENABLE_CONNECT_PROTOCOL and the standard initial WebTransport limits
     *        matching Http2WebTransportSession defaults.
     */
    public function __construct(
        private readonly ?Settings $localSettings = null,
        int $maxSessions = 256,
        int $readChunkSize = 65536,
        int $maxHeaderBytes = 262144,
        int $maxHeaderCount = 512,
        int $maxContinuationFrames = 64,
        ?callable $connectionFactory = null,
        array $extraSettings = [],
    ) {
        if ($maxSessions < 1) {
            throw new InvalidArgumentException('Max sessions must be at least 1');
        }

        if ($readChunkSize < 1) {
            throw new InvalidArgumentException('Read chunk size must be positive');
        }

        if ($maxHeaderBytes < 1) {
            throw new InvalidArgumentException('Max header bytes must be positive');
        }

        if ($maxHeaderCount < 1) {
            throw new InvalidArgumentException('Max header count must be positive');
        }

        if ($maxContinuationFrames < 0) {
            throw new InvalidArgumentException('Max continuation frames must not be negative');
        }

        $this->maxSessions = $maxSessions;
        $this->readChunkSize = $readChunkSize;
        $this->maxHeaderBytes = $maxHeaderBytes;
        $this->maxHeaderCount = $maxHeaderCount;
        $this->maxContinuationFrames = $maxContinuationFrames;
        $this->connectionFactory = $connectionFactory === null ? null : \Closure::fromCallable($connectionFactory);
        $this->extraSettings = $extraSettings;
    }

    /**
     * Registers a listener for incoming WebTransport extended CONNECT requests.
     *
     * The listener receives the HTTP/2 stream id, the request headers and the
     * adapter that owns the request so it can call acceptSession()/rejectSession().
     * Two-argument listeners remain compatible at runtime (the third argument is
     * simply ignored by PHP user-defined callables).
     *
     * @param callable(int, list<array{0: string, 1: string}>, Http2WebTransportAdapter): void $listener
     */
    public function onConnectRequest(callable $listener): self
    {
        $this->connectListeners[] = $listener;

        foreach ($this->attachments as $attachment) {
            $this->bindListener($attachment['adapter'], $listener);
        }

        return $this;
    }

    /**
     * Creates the transport, HTTP/2 connection and WebTransport adapter for a
     * server Connection without entering the pump loop. Listeners registered on
     * this server are bound to the new adapter; a pending CONNECT request that
     * arrives later is dispatched normally.
     *
     * @param string $initialData Bytes already consumed from the Connection by
     *        a protocol detector (for example the HttpServer HTTP/2 preface
     *        reader) that must be fed to the HTTP/2 connection before reading
     *        further bytes from the Connection. Passing this argument (even as
     *        an empty string) declares that the client HTTP/2 connection
     *        preface was already consumed by the caller; the transport replays
     *        it to the HTTP/2 layer before $initialData. Omitting the argument
     *        keeps the raw Connection mode where the stream still starts with
     *        the client connection preface.
     */
    public function attach(Connection $connection, string $initialData = ''): Http2WebTransportAdapter
    {
        return $this->attachConnection($connection, $initialData, \func_num_args() >= 2);
    }

    private function attachConnection(
        Connection $connection,
        string $initialData,
        bool $prefaceConsumed,
    ): Http2WebTransportAdapter {
        $id = \spl_object_id($connection);
        $existing = $this->attachments[$id] ?? null;

        if ($existing !== null && $existing['connection'] === $connection) {
            return $existing['adapter'];
        }

        $buffered = $prefaceConsumed ? ConnectionPreface::BYTES . $initialData : $initialData;
        $transport = new ServerConnectionByteTransport($connection, $this->readChunkSize, $buffered);
        $http2 = $this->createHttp2Connection($transport);
        $adapter = new Http2WebTransportAdapter($http2, $this->maxSessions);
        $http2->onClose(function () use ($connection): void {
            $this->detach($connection);
        });

        foreach ($this->connectListeners as $listener) {
            $this->bindListener($adapter, $listener);
        }

        $this->attachments[$id] = [
            'connection' => $connection,
            'adapter' => $adapter,
        ];

        return $adapter;
    }

    /**
     * Returns the adapter attached to a Connection, if any.
     */
    public function adapterFor(Connection $connection): ?Http2WebTransportAdapter
    {
        $attachment = $this->attachments[\spl_object_id($connection)] ?? null;

        if ($attachment === null || $attachment['connection'] !== $connection) {
            return null;
        }

        return $attachment['adapter'];
    }

    /**
     * Number of currently attached connections.
     */
    public function connectionCount(): int
    {
        return \count($this->attachments);
    }

    /**
     * Pumps the attached adapter once. Attaches the connection on first use.
     * Inside a coroutine this call suspends until data arrives or the transport
     * reaches EOF/closed state.
     */
    private static function connectionIsClosed(Connection $connection): bool
    {
        return $connection->isClosed();
    }

    public function pump(Connection $connection): bool
    {
        if ($connection->isClosed()) {
            $this->detach($connection);

            return false;
        }

        $adapter = $this->adapterFor($connection) ?? $this->attach($connection);
        $result = $adapter->pump();

        if (self::connectionIsClosed($connection) || $adapter->connection()->isClosed()) {
            $this->detach($connection);
        }

        return $result;
    }

    /**
     * Attaches the connection and runs its pump loop cooperatively until the
     * HTTP/2 connection or the underlying server connection is closed.
     *
     * @param string $initialData Bytes already read from the Connection after
     *        its client preface before handing it to WebTransport (see
     *        attach()); passing this argument declares that the preface was
     *        already consumed by the caller.
     *
     * Must be called from inside a coroutine.
     */
    public function serve(Connection $connection, string $initialData = ''): void
    {
        $adapter = $this->attachConnection($connection, $initialData, \func_num_args() >= 2);
        $http2 = $adapter->connection();

        try {
            while (!$connection->isClosed() && !$http2->isClosed()) {
                $adapter->pump();
            }
        } finally {
            $this->detach($connection);

            if (!$http2->isClosed()) {
                $http2->close(ErrorCode::NO_ERROR, 'connection handler finished');
            }

            if (!$connection->isClosed()) {
                $connection->close();
            }
        }
    }

    /**
     * Gracefully closes all attached connections and active sessions.
     */
    public function close(): void
    {
        $attachments = $this->attachments;
        $this->attachments = [];

        foreach ($attachments as $attachment) {
            $adapter = $attachment['adapter'];
            $http2 = $adapter->connection();

            if (!$http2->isClosed() && !$http2->isClosing()) {
                foreach ($adapter->sessions() as $session) {
                    if (!$session->isClosed()) {
                        $session->close(0, 'server closing');
                    }
                }
            }

            if (!$http2->isClosed()) {
                $http2->close(ErrorCode::NO_ERROR, 'server closing');
            }

            if (!$attachment['connection']->isClosed()) {
                $attachment['connection']->close();
            }
        }
    }

    /**
     * @param callable(int, list<array{0: string, 1: string}>, Http2WebTransportAdapter): void $listener
     */
    private function bindListener(Http2WebTransportAdapter $adapter, callable $listener): void
    {
        $adapter->onConnectRequest(
            static function (int $streamId, array $headers) use ($listener, $adapter): void {
                $listener($streamId, $headers, $adapter);
            },
        );
    }

    private function detach(Connection $connection): void
    {
        $id = \spl_object_id($connection);
        $attachment = $this->attachments[$id] ?? null;

        if ($attachment !== null && $attachment['connection'] === $connection) {
            unset($this->attachments[$id]);
        }
    }

    private function createHttp2Connection(ByteTransport $transport): Http2Connection
    {
        if ($this->connectionFactory !== null) {
            return ($this->connectionFactory)($transport, true);
        }

        return new Http2Connection(
            $transport,
            true,
            $this->localSettings,
            $this->maxHeaderBytes,
            $this->maxHeaderCount,
            $this->maxContinuationFrames,
            extraSettings: WebTransportHttp2Settings::webTransportServerExtras($this->extraSettings),
        );
    }
}
