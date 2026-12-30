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
use Renesans\Server\Internal\BufferBudget;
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

    private ?BufferBudget $bufferBudget = null;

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
        $this->forceCloseTimer?->cancel();
        $this->forceCloseTimer = null;
        $this->acceptBackoffTimer?->cancel();
        $this->acceptBackoffTimer = null;
        $this->acceptFailurePolicy->recordSuccess();
        $this->bufferBudget = new BufferBudget($this->options->maxTotalReadBufferBytes);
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
        $server = $this->server;

        if (!$this->running || !\is_resource($server)) {
            throw new ServerException('Server is not running');
        }

        $next = $tls ?? $this->tls;

        if ($next === null) {
            throw new ServerException('TLS is not configured');
        }

        $this->validateTlsFiles($next);
        $sslOptions = ['ssl' => self::buildSslOptions($next)];

        if (\function_exists('stream_context_set_options')) {
            $result = self::quietBool(fn (): bool => \stream_context_set_options($server, $sslOptions));
        } else {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $result = @\stream_context_set_option($server, $sslOptions);
        }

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
                bufferBudget: $this->bufferBudget,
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
            try {
                $handler($error);
            } catch (\Throwable $handlerError) {
                \error_log('Accept error handler failed: ' . $handlerError->getMessage());
            }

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

        $continue = function () use ($id): void {
            $this->continueTlsHandshake($id);
        };
        $handshake->watcher = $this->loop->onStream($stream, $continue, $continue);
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
            $this->bufferBudget,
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

        if (!\extension_loaded('openssl') || !\function_exists('openssl_x509_read')) {
            throw new ServerException('TLS requires the OpenSSL extension');
        }

        $certPem = self::quietStringOrFalse(fn (): string|false => \file_get_contents($tls->localCert));
        if (!\is_string($certPem)) {
            throw new ServerException('TLS certificate file is not readable: ' . $tls->localCert);
        }

        $keyPem = $tls->localKey !== null ? self::quietStringOrFalse(fn (): string|false => \file_get_contents($key)) : $certPem;
        if (!\is_string($keyPem)) {
            throw new ServerException('TLS key file is not readable: ' . $key);
        }

        while (\openssl_error_string() !== false) {
        }

        $certificate = self::quietOpenSslCertificate(fn (): \OpenSSLCertificate|false => \openssl_x509_read($certPem));
        if ($certificate === false) {
            $this->clearOpenSslErrors();
            throw new ServerException('TLS certificate is invalid: ' . $tls->localCert);
        }

        $privateKey = self::quietOpenSslPrivateKey(fn (): \OpenSSLAsymmetricKey|false => \openssl_pkey_get_private($keyPem, $tls->passphrase));

        if ($privateKey === false && $tls->localKey === null) {
            $block = self::extractPrivateKeyBlock($keyPem);
            if ($block !== null) {
                $privateKey = self::quietOpenSslPrivateKey(fn (): \OpenSSLAsymmetricKey|false => \openssl_pkey_get_private($block, $tls->passphrase));
            }
        }

        if ($privateKey === false) {
            $this->clearOpenSslErrors();
            throw new ServerException('TLS key is invalid or passphrase is wrong: ' . $key);
        }

        if (!self::quietBool(fn (): bool => \openssl_x509_check_private_key($certificate, $privateKey))) {
            $this->clearOpenSslErrors();
            throw new ServerException('TLS certificate and private key do not match');
        }

        $this->clearOpenSslErrors();
    }

    private static function extractPrivateKeyBlock(string $pem): ?string
    {
        if (\preg_match('/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?-----END [A-Z0-9 ]*PRIVATE KEY-----/s', $pem, $matches) !== 1) {
            return null;
        }

        return $matches[0];
    }

    private function clearOpenSslErrors(): void
    {
        while (\openssl_error_string() !== false) {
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

    private static function quietOpenSslCertificate(callable $operation): \OpenSSLCertificate|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return $result instanceof \OpenSSLCertificate ? $result : false;
        } finally {
            restore_error_handler();
        }
    }

    private static function quietOpenSslPrivateKey(callable $operation): \OpenSSLAsymmetricKey|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return $result instanceof \OpenSSLAsymmetricKey ? $result : false;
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
