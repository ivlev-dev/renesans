<?php

declare(strict_types=1);

namespace Renesans\Server;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\TimeoutException as CoroutineTimeoutException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\StreamWatcher;
use Renesans\EventLoop\Timer;
use Renesans\Server\Exception\ServerAlreadyRunningException;
use Renesans\Server\Exception\ServerException;
use Renesans\Server\Internal\AcceptFailureClassifier;
use Renesans\Server\Internal\AcceptFailureKind;
use Renesans\Server\Internal\AcceptFailurePolicy;
use Renesans\Server\Internal\TlsHandshake;

use function Renesans\Coroutine\await;
use function Renesans\Coroutine\timeout;

final class TcpServer
{
    private readonly string $address;

    private readonly ServerOptions $options;

    private ?TlsOptions $tls;

    private readonly EventLoop $loop;

    /** @var list<callable(Connection): void> */
    private array $connectionHandlers = [];

    /** @var resource|null */
    private mixed $server = null;

    private ?StreamWatcher $acceptWatcher = null;

    private bool $running = false;

    /** @var array<int, Connection> */
    private array $connections = [];

    /** @var array<int, TlsHandshake> */
    private array $pendingHandshakes = [];

    private int $nextConnectionId = 0;

    /** @var list<Deferred<null>> */
    private array $stopWaiters = [];

    private ?Timer $forceCloseTimer = null;

    private readonly AcceptFailurePolicy $acceptFailurePolicy;

    private ?Timer $acceptBackoffTimer = null;

    /** @var (\Closure(\Throwable): void)|null */
    private ?\Closure $acceptErrorHandler = null;

    private string $boundAddress = '';

    private string $host = '';

    private int $port = 0;

    public function __construct(string $address = '127.0.0.1:0', ?ServerOptions $options = null, ?EventLoop $loop = null)
    {
        $this->address = self::normalizeAddress($address);
        $this->options = $options ?? new ServerOptions();
        $this->tls = $this->options->tls;
        $this->loop = $loop ?? Loop::get();
        $this->acceptFailurePolicy = new AcceptFailurePolicy();
    }

    /**
     * @param (callable(\Throwable): void)|null $handler
     */
    public function setAcceptErrorHandler(?callable $handler): self
    {
        $this->acceptErrorHandler = $handler === null ? null : \Closure::fromCallable($handler);

        return $this;
    }

    public function getAcceptFailureCount(): int
    {
        return $this->acceptFailurePolicy->totalFailures();
    }

    public function getConsecutiveAcceptFailures(): int
    {
        return $this->acceptFailurePolicy->consecutiveFailures();
    }

    public function getAcceptBackoffCount(): int
    {
        return $this->acceptFailurePolicy->backoffCount();
    }

    /**
     * @param callable(Connection): void $handler
     */
    public function onConnection(callable $handler): self
    {
        $this->connectionHandlers[] = $handler;

        return $this;
    }

    public function start(): void
    {
        if ($this->running) {
            throw new ServerAlreadyRunningException('Server is already running');
        }

        $contextOptions = [
            'socket' => [
                'backlog' => $this->options->backlog,
                'so_reuseaddr' => true,
                'tcp_nodelay' => true,
            ],
        ];

        if ($this->options->reusePort) {
            $contextOptions['socket']['so_reuseport'] = true;
        }

        $tls = $this->tls;

        if ($tls !== null) {
            $this->validateTlsFiles($tls);
            $contextOptions['ssl'] = self::buildSslOptions($tls);
        }

        $context = \stream_context_create($contextOptions);
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $server = @\stream_socket_server(
            $this->address,
            $errno,
            $errstr,
            \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN,
            $context,
        );

        if ($server === false) {
            throw new ServerException(
                \sprintf('Failed to start server on %s: [%d] %s', $this->address, $errno, $errstr),
                (int) $errno,
            );
        }

        \stream_set_blocking($server, false);

        $bound = \stream_socket_get_name($server, false);

        if ($bound === false || $bound === '') {
            \fclose($server);

            throw new ServerException('Failed to determine bound server address');
        }

        $this->server = $server;
        $this->boundAddress = $bound;
        [$this->host, $this->port] = self::parseBoundAddress($bound);
        $this->running = true;
        $this->acceptBackoffTimer?->cancel();
        $this->acceptBackoffTimer = null;
        $this->acceptFailurePolicy->recordSuccess();
        $this->acceptWatcher = $this->loop->onReadable($server, $this->accept(...));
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

    public function serve(): void
    {
        if (!$this->running) {
            $this->start();
        }

        $this->loop->run();
    }

    public function stop(?float $timeout = null): void
    {
        if ($timeout !== null && (!\is_finite($timeout) || $timeout < 0.0)) {
            throw new \InvalidArgumentException('Timeout must be a finite non-negative number');
        }

        if ($this->running) {
            $this->running = false;
            $watcher = $this->acceptWatcher;
            $this->acceptWatcher = null;

            if ($watcher !== null) {
                $watcher->cancel();
            }

            $this->acceptBackoffTimer?->cancel();
            $this->acceptBackoffTimer = null;
            $this->acceptFailurePolicy->recordSuccess();
            $server = $this->server;
            $this->server = null;

            if (\is_resource($server)) {
                \fclose($server);
            }
        }

        $this->abortAllHandshakes();

        if ($this->connections === []) {
            $this->resolveStopWaiters();

            return;
        }

        $insideCoroutine = Coroutine::getCurrent() !== null;

        if (!$insideCoroutine) {
            if ($timeout === null || $timeout === 0.0) {
                $this->forceCloseAll();

                return;
            }

            if ($this->forceCloseTimer === null) {
                $this->forceCloseTimer = $this->loop->delay($timeout, function (): void {
                    $this->forceCloseTimer = null;
                    $this->forceCloseAll();
                });
            }

            return;
        }

        if ($timeout === 0.0) {
            $this->forceCloseAll();

            return;
        }

        $deferred = new Deferred($this->loop);
        $this->stopWaiters[] = $deferred;

        if ($timeout === null) {
            await($deferred->getFuture());

            return;
        }

        try {
            await(timeout($deferred->getFuture(), $timeout));
        } catch (CoroutineTimeoutException) {
            $this->forceCloseAll();
        }
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function getLoop(): EventLoop
    {
        return $this->loop;
    }

    public function getTlsOptions(): ?TlsOptions
    {
        return $this->tls;
    }

    public function reloadTlsCertificates(?TlsOptions $tls = null): void
    {
        if (!$this->running || !\is_resource($this->server)) {
            throw new ServerException('Server is not running');
        }

        $next = $tls ?? $this->tls;

        if ($next === null) {
            throw new ServerException('TLS is not configured');
        }

        $this->validateTlsFiles($next);
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $result = @\stream_context_set_option($this->server, ['ssl' => self::buildSslOptions($next)]);

        if (!$result) {
            throw new ServerException('Failed to reload TLS certificates');
        }

        $this->tls = $next;
    }

    public function reload(?TlsOptions $tls = null): void
    {
        $this->reloadTlsCertificates($tls);
    }

    public function getConnectionCount(): int
    {
        return \count($this->connections);
    }

    public function __destruct()
    {
        if ($this->running) {
            $this->running = false;
            $this->acceptWatcher?->cancel();
            $this->acceptWatcher = null;

            if (\is_resource($this->server)) {
                \fclose($this->server);
            }

            $this->server = null;
        }

        $this->forceCloseTimer?->cancel();
        $this->forceCloseTimer = null;
        $this->acceptBackoffTimer?->cancel();
        $this->acceptBackoffTimer = null;

        $this->abortAllHandshakes();

        foreach ($this->connections as $connection) {
            $connection->close();
        }

        $this->connections = [];
    }

    private function accept(mixed $server, StreamWatcher $watcher): void
    {
        if (!$this->running) {
            return;
        }

        while (true) {
            $peerName = '';
            \error_clear_last();
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $stream = @\stream_socket_accept($server, 0, $peerName);

            if ($stream === false) {
                $this->handleAcceptFailure($watcher);

                return;
            }

            $this->acceptFailurePolicy->recordSuccess();

            if (\count($this->connections) + \count($this->pendingHandshakes) >= $this->options->maxConnections) {
                \fclose($stream);

                continue;
            }

            \stream_set_blocking($stream, false);
            $localName = \stream_socket_get_name($stream, false);
            $id = ++$this->nextConnectionId;

            if ($this->tls !== null) {
                $this->beginTlsHandshake(
                    $id,
                    $stream,
                    \is_string($peerName) ? $peerName : '',
                    \is_string($localName) ? $localName : '',
                );

                continue;
            }

            $connection = new Connection(
                $id,
                $stream,
                \is_string($peerName) ? $peerName : '',
                \is_string($localName) ? $localName : '',
                $this->options,
                $this->loop,
            );
            $this->connections[$id] = $connection;
            $this->spawnConnectionHandler($connection, $id);
        }
    }

    private function handleAcceptFailure(StreamWatcher $watcher): void
    {
        $lastError = \error_get_last();
        $message = $lastError !== null ? $lastError['message'] : null;
        $kind = AcceptFailureClassifier::classify($message);

        if ($kind === AcceptFailureKind::WouldBlock) {
            return;
        }

        if ($this->acceptBackoffTimer !== null) {
            $watcher->cancel();

            if ($this->acceptWatcher === $watcher) {
                $this->acceptWatcher = null;
            }

            return;
        }

        $delay = $this->acceptFailurePolicy->recordFailure();
        $this->reportAcceptFailure($kind, $message, $delay);

        if (!$this->running) {
            return;
        }

        $watcher->cancel();

        if ($this->acceptWatcher === $watcher) {
            $this->acceptWatcher = null;
        }

        $this->acceptBackoffTimer = $this->loop->delay($delay, function (): void {
            $this->acceptBackoffTimer = null;

            if (!$this->running || !\is_resource($this->server)) {
                return;
            }

            $this->acceptWatcher = $this->loop->onReadable($this->server, $this->accept(...));
        });
    }

    private function reportAcceptFailure(AcceptFailureKind $kind, ?string $message, float $delay): void
    {
        $error = new ServerException(\sprintf(
            'Accept failed (%s): %s; retrying in %.3fs',
            $kind->name,
            $message ?? 'unknown error',
            $delay,
        ));
        $handler = $this->acceptErrorHandler;

        if ($handler !== null) {
            $handler($error);

            return;
        }

        \error_log($error->getMessage());
    }

    private function beginTlsHandshake(int $id, mixed $stream, string $peerName, string $localName): void
    {
        if (!\is_resource($stream)) {
            return;
        }

        $method = $this->tlsCryptoMethod();
        $this->pendingHandshakes[$id] = new TlsHandshake($stream, $peerName, $localName);

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $result = @\stream_socket_enable_crypto($stream, true, $method);

        if ($result === true) {
            $this->completeTlsHandshake($id);

            return;
        }

        if ($result === false) {
            $this->abortTlsHandshake($id);

            return;
        }

        $tls = $this->tls;
        $timeout = $tls !== null ? $tls->handshakeTimeout : 0.0;
        $handshake = $this->pendingHandshakes[$id];

        if ($timeout > 0.0) {
            $handshake->timer = $this->loop->delay($timeout, function () use ($id): void {
                $this->abortTlsHandshake($id);
            });
        }

        $handshake->watcher = $this->loop->onReadable($stream, function () use ($id): void {
            $this->continueTlsHandshake($id);
        });
    }

    private function continueTlsHandshake(int $id): void
    {
        $handshake = $this->pendingHandshakes[$id] ?? null;

        if ($handshake === null) {
            return;
        }

        $stream = $handshake->stream;

        if (!\is_resource($stream)) {
            $this->abortTlsHandshake($id);

            return;
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $result = @\stream_socket_enable_crypto($stream, true, $this->tlsCryptoMethod());

        if ($result === true) {
            $this->completeTlsHandshake($id);

            return;
        }

        if ($result === false) {
            $this->abortTlsHandshake($id);
        }
    }

    private function completeTlsHandshake(int $id): void
    {
        $handshake = $this->pendingHandshakes[$id] ?? null;

        if ($handshake === null) {
            return;
        }

        unset($this->pendingHandshakes[$id]);
        $this->cancelHandshakeResources($handshake);
        $stream = $handshake->stream;

        if (!\is_resource($stream)) {
            return;
        }

        [$protocol, $alpn, $cipher] = self::readTlsCryptoMetadata($stream);
        $connection = new Connection(
            $id,
            $stream,
            $handshake->peer,
            $handshake->local,
            $this->options,
            $this->loop,
            true,
            $protocol,
            $alpn,
            $cipher,
        );
        $this->connections[$id] = $connection;
        $this->spawnConnectionHandler($connection, $id);
    }

    private function abortTlsHandshake(int $id): void
    {
        $handshake = $this->pendingHandshakes[$id] ?? null;

        if ($handshake === null) {
            return;
        }

        unset($this->pendingHandshakes[$id]);
        $this->cancelHandshakeResources($handshake);
        $stream = $handshake->stream;

        if (\is_resource($stream)) {
            \fclose($stream);
        }
    }

    private function abortAllHandshakes(): void
    {
        $ids = \array_keys($this->pendingHandshakes);

        foreach ($ids as $id) {
            $this->abortTlsHandshake($id);
        }
    }

    private function cancelHandshakeResources(TlsHandshake $handshake): void
    {
        $watcher = $handshake->watcher;

        if ($watcher !== null && $watcher->isActive()) {
            $watcher->cancel();
        }

        $timer = $handshake->timer;

        if ($timer !== null) {
            $timer->cancel();
        }
    }

    /**
     * @return array{?string, ?string, ?string}
     */
    private static function readTlsCryptoMetadata(mixed $stream): array
    {
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $meta = @\stream_get_meta_data($stream);
        $crypto = $meta['crypto'] ?? null;

        if (!\is_array($crypto)) {
            return [null, null, null];
        }

        $protocol = $crypto['protocol'];
        $alpn = $crypto['alpn_protocol'] ?? null;
        $cipher = $crypto['cipher_name'];

        return [
            $protocol !== '' ? $protocol : null,
            \is_string($alpn) && $alpn !== '' ? $alpn : null,
            $cipher !== '' ? $cipher : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildSslOptions(TlsOptions $tls): array
    {
        $sslOptions = [
            'local_cert' => $tls->localCert,
            'local_pk' => $tls->localKey ?? $tls->localCert,
            'verify_peer' => $tls->verifyPeer,
            'allow_self_signed' => $tls->allowSelfSigned,
            'verify_peer_name' => $tls->verifyPeer && $tls->verifyPeerName,
        ];

        if ($tls->passphrase !== null) {
            $sslOptions['passphrase'] = $tls->passphrase;
        }

        if ($tls->ciphers !== null) {
            $sslOptions['ciphers'] = $tls->ciphers;
        }

        if ($tls->alpnProtocols !== []) {
            $sslOptions['alpn_protocols'] = \implode(',', $tls->alpnProtocols);
        }

        return $sslOptions;
    }

    private function tlsCryptoMethod(): int
    {
        return $this->tls !== null ? $this->tls->cryptoMethod() : \STREAM_CRYPTO_METHOD_TLS_SERVER;
    }

    private function validateTlsFiles(TlsOptions $tls): void
    {
        if (!\is_file($tls->localCert) || !\is_readable($tls->localCert)) {
            throw new ServerException('TLS certificate file is not readable: ' . $tls->localCert);
        }

        $key = $tls->localKey ?? $tls->localCert;

        if (!\is_file($key) || !\is_readable($key)) {
            throw new ServerException('TLS key file is not readable: ' . $key);
        }
    }

    private function spawnConnectionHandler(Connection $connection, int $id): void
    {
        Coroutine::createOn($this->loop, function () use ($connection, $id): void {
            try {
                foreach ($this->connectionHandlers as $handler) {
                    $handler($connection);

                    if ($connection->isClosed()) {
                        break;
                    }
                }
            } catch (\Throwable $error) {
                $this->loop->queue(static function () use ($error): void {
                    throw $error;
                });
            } finally {
                $connection->close();
                $this->removeConnection($id);
            }
        });
    }

    private function removeConnection(int $id): void
    {
        unset($this->connections[$id]);

        if ($this->connections === []) {
            if ($this->forceCloseTimer !== null) {
                $this->forceCloseTimer->cancel();
                $this->forceCloseTimer = null;
            }

            $this->resolveStopWaiters();
        }
    }

    private function forceCloseAll(): void
    {
        if ($this->forceCloseTimer !== null) {
            $this->forceCloseTimer->cancel();
            $this->forceCloseTimer = null;
        }

        $connections = $this->connections;
        $this->connections = [];

        foreach ($connections as $connection) {
            $connection->close();
        }

        $this->resolveStopWaiters();
    }

    private function resolveStopWaiters(): void
    {
        if ($this->stopWaiters === []) {
            return;
        }

        $waiters = $this->stopWaiters;
        $this->stopWaiters = [];

        foreach ($waiters as $deferred) {
            if (!$deferred->isSettled()) {
                $deferred->resolve(null);
            }
        }
    }

    private function assertStarted(): void
    {
        if (!$this->running) {
            throw new \LogicException('Server is not started');
        }
    }

    private static function normalizeAddress(string $address): string
    {
        $address = \trim($address);

        if ($address === '') {
            throw new \InvalidArgumentException('Address must not be empty');
        }

        $schemePosition = \strpos($address, '://');

        if ($schemePosition === false) {
            $normalized = 'tcp://' . $address;
        } else {
            $scheme = \strtolower(\substr($address, 0, $schemePosition));

            if ($scheme !== 'tcp') {
                throw new \InvalidArgumentException('Only tcp scheme is supported');
            }

            $normalized = $address;
        }

        $hostPort = \substr($normalized, 6);

        if ($hostPort === '' || !\str_contains($hostPort, ':')) {
            throw new \InvalidArgumentException('Address must include a port');
        }

        return $normalized;
    }

    /**
     * @return array{string, int}
     */
    private static function parseBoundAddress(string $bound): array
    {
        if (\str_starts_with($bound, '[')) {
            $closing = \strrpos($bound, ']');

            if ($closing === false) {
                throw new ServerException('Invalid bound address: ' . $bound);
            }

            $host = \substr($bound, 1, $closing - 1);
            $port = (int) \substr($bound, $closing + 2);

            return [$host, $port];
        }

        $separator = \strrpos($bound, ':');

        if ($separator === false) {
            throw new ServerException('Invalid bound address: ' . $bound);
        }

        return [\substr($bound, 0, $separator), (int) \substr($bound, $separator + 1)];
    }
}
