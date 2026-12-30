<?php

declare(strict_types=1);

namespace Renesans\Http;

use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Log\LoggerInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Dev\ErrorRendererInterface;
use Renesans\Http\Internal\Server\ConnectionPrefaceDetector;
use Renesans\Http\Internal\Server\ErrorResponseFactory;
use Renesans\Http\Internal\Server\H2cUpgradeNegotiator;
use Renesans\Http\Internal\Server\Http2ConnectionRunner;
use Renesans\Http\Internal\Server\HttpConnectionHandler;
use Renesans\Http\Internal\Server\RequestErrorTracker;
use Renesans\Http\Internal\Server\RequestLifecycleEvents;
use Renesans\Http\Internal\Server\RequestPipeline;
use Renesans\Http\Internal\Server\RequestScopeRunner;
use Renesans\Http\Internal\Server\ServerRequestDispatcher;
use Renesans\Http\Internal\Server\UpgradeHandlerRegistry;
use Renesans\Http\Internal\Server\UpgradeHandshakeProcessor;
use Renesans\Http\Internal\Server\UpgradePipelineRunner;
use Renesans\Server\Connection;
use Renesans\Server\ServerOptions;
use Renesans\Server\TcpServer;
use Renesans\Server\TlsOptions;

final class HttpServer
{
    private readonly TcpServer $server;

    private readonly HttpServerOptions $options;

    private readonly RequestLifecycleEvents $lifecycleEvents;

    private readonly RequestScopeRunner $requestScope;

    private readonly ErrorResponseFactory $errorResponses;

    private readonly RequestPipeline $pipeline;

    private readonly UpgradeHandlerRegistry $upgradeHandlers;

    private readonly Http2ConnectionRunner $http2;

    private readonly HttpConnectionHandler $connectionHandler;

    public function __construct(
        string $address = '127.0.0.1:0',
        ?ServerOptions $serverOptions = null,
        ?EventLoop $loop = null,
        ?HttpServerOptions $options = null,
        ?RequestScopeInterface $requestScope = null,
        ?PsrEventDispatcherInterface $eventDispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->options = $options ?? new HttpServerOptions();
        $this->lifecycleEvents = new RequestLifecycleEvents($eventDispatcher);
        $this->requestScope = new RequestScopeRunner($requestScope);
        $this->errorResponses = new ErrorResponseFactory();
        $errorTracker = new RequestErrorTracker();
        $this->pipeline = new RequestPipeline($this->errorResponses, $errorTracker);
        $dispatcher = new ServerRequestDispatcher($this->pipeline, $this->lifecycleEvents, $errorTracker);
        $this->http2 = new Http2ConnectionRunner(
            $this->options,
            $dispatcher->dispatch(...),
            $this->requestScope,
            $logger,
            $dispatcher->dispatchError(...),
        );
        $this->upgradeHandlers = new UpgradeHandlerRegistry();
        $upgradePipeline = new UpgradePipelineRunner($this->pipeline, $errorTracker);
        $upgradeProcessor = new UpgradeHandshakeProcessor(
            $this->options,
            $upgradePipeline,
            $this->errorResponses,
            $this->requestScope,
        );
        $this->connectionHandler = new HttpConnectionHandler(
            $this->options,
            $dispatcher,
            $this->http2,
            new ConnectionPrefaceDetector($this->options),
            new H2cUpgradeNegotiator(),
            $this->upgradeHandlers,
            $upgradeProcessor,
            $this->requestScope,
            $logger,
        );
        $this->server = new TcpServer($address, $serverOptions, $loop ?? Loop::get());
        $this->server->onConnection($this->connectionHandler->handle(...));
    }

    public function setProblemDetails(bool $enabled = true): self
    {
        $this->errorResponses->setProblemDetails($enabled);

        return $this;
    }

    public function isProblemDetailsEnabled(): bool
    {
        return $this->errorResponses->isProblemDetailsEnabled();
    }

    public function setErrorDebug(bool $enabled = true): self
    {
        $this->errorResponses->setErrorDebug($enabled);

        return $this;
    }

    public function isErrorDebugEnabled(): bool
    {
        return $this->errorResponses->isErrorDebugEnabled();
    }

    public function setErrorRenderer(?ErrorRendererInterface $renderer): self
    {
        $this->errorResponses->setErrorRenderer($renderer);

        return $this;
    }

    public function getErrorRenderer(): ?ErrorRendererInterface
    {
        return $this->errorResponses->getErrorRenderer();
    }

    public function setEventDispatcher(?PsrEventDispatcherInterface $eventDispatcher): self
    {
        $this->lifecycleEvents->setEventDispatcher($eventDispatcher);

        return $this;
    }

    public function getEventDispatcher(): ?PsrEventDispatcherInterface
    {
        return $this->lifecycleEvents->getEventDispatcher();
    }

    public function setRequestScope(?RequestScopeInterface $requestScope): self
    {
        $this->requestScope->setScope($requestScope);

        return $this;
    }

    public function setLogger(?LoggerInterface $logger): self
    {
        $this->http2->setLogger($logger);
        $this->connectionHandler->setLogger($logger);

        return $this;
    }

    public function getLogger(): ?LoggerInterface
    {
        return $this->http2->getLogger();
    }

    public function getRequestScope(): ?RequestScopeInterface
    {
        return $this->requestScope->getScope();
    }

    public function setHandler(callable|RequestHandlerInterface $handler): self
    {
        $this->pipeline->setHandler($handler);

        return $this;
    }

    public function use(MiddlewareInterface|callable $middleware): self
    {
        $this->pipeline->use($middleware);

        return $this;
    }

    public function setErrorHandler(?callable $handler): self
    {
        $this->errorResponses->setErrorHandler($handler);

        return $this;
    }

    /**
     * @param (callable(ServerRequestInterface): iterable<PushRequest>)|null $handler
     */
    public function setPushHandler(?callable $handler): self
    {
        $this->http2->setPushHandler($handler);

        return $this;
    }

    /**
     * @param (callable(ServerRequestInterface): iterable<PushRequest>)|null $handler
     */
    public function onPush(?callable $handler): self
    {
        return $this->setPushHandler($handler);
    }

    public function onUpgrade(string $protocol, callable|UpgradeHandlerInterface $handler): self
    {
        $this->upgradeHandlers->register($protocol, $handler);

        return $this;
    }

    /**
     * Registers a handler for HTTP/2 connections that should be served by an
     * external HTTP/2 protocol stack such as WebTransport over HTTP/2.
     *
     * When set, every HTTP/2 connection detected by HttpServer (TLS ALPN h2 or
     * a cleartext prior-knowledge connection preface) is handed to this handler
     * along with the Connection and any bytes already buffered after the client
     * connection preface. The handler receives the raw Connection and is
     * expected to pump it (for example Http2WebTransportServer::serve()) until
     * it closes.
     *
     * HTTP/1.1 requests on the same HttpServer continue through the normal
     * request pipeline, and clear-text h2c upgrade requests are not routed to
     * this handler (they keep using the built-in HTTP/2 layer). While this
     * handler is set, ordinary PSR HTTP/2 requests on HTTP/2 connections are
     * not served by the built-in HTTP/2 layer: this is an explicit,
     * connection-level mutually exclusive mode, not simultaneous PSR HTTP/2
     * and WebTransport multiplexing.
     *
     * @param callable(Connection, string): void $handler
     */
    public function onWebTransport(callable $handler): self
    {
        $this->http2->setWebTransportHandler($handler);

        return $this;
    }

    public function start(): void
    {
        $this->server->start();
    }

    public function serve(): void
    {
        $this->server->serve();
    }

    public function stop(?float $timeout = null): void
    {
        $this->server->stop($timeout);
    }

    public function isRunning(): bool
    {
        return $this->server->isRunning();
    }

    public function getAddress(): string
    {
        return $this->server->getAddress();
    }

    public function getHost(): string
    {
        return $this->server->getHost();
    }

    public function getPort(): int
    {
        return $this->server->getPort();
    }

    public function getConnectionCount(): int
    {
        return $this->server->getConnectionCount();
    }

    public function getServer(): TcpServer
    {
        return $this->server;
    }

    public function getLoop(): EventLoop
    {
        return $this->server->getLoop();
    }

    public function getOptions(): HttpServerOptions
    {
        return $this->options;
    }

    public function reloadTlsCertificates(?TlsOptions $tls = null): void
    {
        $this->server->reloadTlsCertificates($tls);
    }

    public function reload(?TlsOptions $tls = null): void
    {
        $this->reloadTlsCertificates($tls);
    }
}
