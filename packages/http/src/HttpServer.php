<?php

declare(strict_types=1);

namespace Renesans\Http;

use InvalidArgumentException;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Internal\CallableHandler;
use Renesans\Http\Internal\CallableMiddleware;
use Renesans\Http\Internal\ConnectionReader;
use Renesans\Http\Internal\ErrorHandlingHandler;
use Renesans\Http\Internal\Http1BodyStream;
use Renesans\Http\Internal\Http2Connection;
use Renesans\Http\Internal\HttpException;
use Renesans\Http\Internal\HttpRequestParser;
use Renesans\Http\Internal\MiddlewareHandler;
use Renesans\Http\Internal\RequestContext;
use Renesans\Http\Internal\ResponseSerializer;
use Renesans\Http\Dev\ErrorRendererInterface;
use Renesans\Http\Events\RequestFailed;
use Renesans\Http\Events\RequestHandled;
use Renesans\Http\Error\ExceptionMapper;
use Renesans\Http\Events\RequestReceived;
use Renesans\Http\Message\ReasonPhrases;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Settings;
use Renesans\Server\Connection;
use Renesans\Server\Exception\ConnectionClosedException;
use Renesans\Server\Exception\LimitExceededException;
use Renesans\Server\Exception\TimeoutException;
use Renesans\Server\ServerOptions;
use Renesans\Server\TcpServer;
use Renesans\Server\TlsOptions;
use Throwable;

use function Renesans\Coroutine\await;

final class HttpServer
{
    private const string ERROR_RESPONSE_HEADER = 'X-Renesans-Error-Response';

    private const string UPGRADE_CONTINUE_HEADER = 'X-Renesans-Upgrade-Continue';

    private readonly TcpServer $server;

    private readonly HttpServerOptions $options;

    /** @var RequestHandlerInterface|callable|null */
    private mixed $handler = null;

    /** @var list<MiddlewareInterface|callable> */
    private array $middlewares = [];

    private ?RequestHandlerInterface $dispatcher = null;

    /** @var callable(Throwable, ?ServerRequestInterface): mixed|null */
    private mixed $errorHandler = null;

    private ?RequestScopeInterface $requestScope;

    /** @var array<string, callable(UpgradeContext): void|UpgradeHandlerInterface> */
    private array $upgradeHandlers = [];

    /** @var (callable(ServerRequestInterface): iterable<PushRequest>)|null */
    private mixed $pushHandler = null;

    /** @var (callable(Connection, string): void)|null */
    private mixed $webTransportHandler = null;

    private ?PsrEventDispatcherInterface $eventDispatcher;

    /** @var \WeakMap<RequestContext, Throwable>|null */
    private ?\WeakMap $requestErrors = null;

    private bool $problemDetails = false;

    private bool $errorDebug = false;

    private ?ErrorRendererInterface $errorRenderer = null;

    private readonly ExceptionMapper $exceptionMapper;

    public function __construct(
        string $address = '127.0.0.1:0',
        ?ServerOptions $serverOptions = null,
        ?EventLoop $loop = null,
        ?HttpServerOptions $options = null,
        ?RequestScopeInterface $requestScope = null,
        ?PsrEventDispatcherInterface $eventDispatcher = null,
    ) {
        $this->options = $options ?? new HttpServerOptions();
        $this->requestScope = $requestScope;
        $this->eventDispatcher = $eventDispatcher;
        $this->exceptionMapper = new ExceptionMapper();
        $this->server = new TcpServer($address, $serverOptions, $loop ?? Loop::get());
        $this->server->onConnection($this->handleConnection(...));
    }

    public function setProblemDetails(bool $enabled = true): self
    {
        $this->problemDetails = $enabled;

        return $this;
    }

    public function isProblemDetailsEnabled(): bool
    {
        return $this->problemDetails;
    }

    public function setErrorDebug(bool $enabled = true): self
    {
        $this->errorDebug = $enabled;

        return $this;
    }

    public function isErrorDebugEnabled(): bool
    {
        return $this->errorDebug;
    }

    public function setErrorRenderer(?ErrorRendererInterface $renderer): self
    {
        $this->errorRenderer = $renderer;

        return $this;
    }

    public function getErrorRenderer(): ?ErrorRendererInterface
    {
        return $this->errorRenderer;
    }

    public function setEventDispatcher(?PsrEventDispatcherInterface $eventDispatcher): self
    {
        $this->eventDispatcher = $eventDispatcher;

        return $this;
    }

    public function getEventDispatcher(): ?PsrEventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    public function setRequestScope(?RequestScopeInterface $requestScope): self
    {
        $this->requestScope = $requestScope;

        return $this;
    }

    public function getRequestScope(): ?RequestScopeInterface
    {
        return $this->requestScope;
    }

    public function setHandler(callable|RequestHandlerInterface $handler): self
    {
        $this->handler = $handler;
        $this->dispatcher = null;

        return $this;
    }

    public function use(MiddlewareInterface|callable $middleware): self
    {
        $this->middlewares[] = $middleware;
        $this->dispatcher = null;

        return $this;
    }

    public function setErrorHandler(?callable $handler): self
    {
        $this->errorHandler = $handler;

        return $this;
    }

    /**
     * @param (callable(ServerRequestInterface): iterable<PushRequest>)|null $handler
     */
    public function setPushHandler(?callable $handler): self
    {
        $this->pushHandler = $handler;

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
        $normalized = \strtolower(\trim($protocol));

        if ($normalized === '') {
            throw new InvalidArgumentException('Upgrade protocol must not be empty');
        }

        $this->upgradeHandlers[$normalized] = $handler;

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
        $this->webTransportHandler = $handler;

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

    private function handleConnection(Connection $connection): void
    {
        $reader = new ConnectionReader($connection, $this->options->readChunkSize);
        $parser = new HttpRequestParser($this->options);
        $alpnProtocol = $connection->isTls() ? $connection->getTlsAlpnProtocol() : null;

        if ($alpnProtocol === 'h2') {
            if (!$this->options->http2Enabled) {
                return;
            }

            $this->handleTlsHttp2($connection, $reader);

            return;
        }

        $cleartextHttp2 = !$connection->isTls();
        $checkedPreface = false;

        while (!$connection->isClosed()) {
            if (!$checkedPreface) {
                $checkedPreface = true;

                if ($cleartextHttp2 && $this->options->http2Enabled) {
                    try {
                        $preface = $reader->peekPrefix(
                            ConnectionPreface::BYTES,
                            $this->prefaceTimeout(),
                        );
                    } catch (ConnectionClosedException | TimeoutException | LimitExceededException) {
                        return;
                    }

                    if ($preface) {
                        try {
                            $reader->readExact(\strlen(ConnectionPreface::BYTES));
                        } catch (Throwable) {
                            return;
                        }

                        $this->startHttp2Connection($connection, $reader->takeBuffered());

                        return;
                    }
                }
            }

            try {
                $request = $parser->parse($reader, $connection);
            } catch (HttpException $error) {
                $this->sendParserError($connection, $error);

                return;
            } catch (ConnectionClosedException | TimeoutException | LimitExceededException) {
                return;
            } catch (Throwable) {
                $this->sendParserError($connection, new HttpException(500));

                return;
            }

            if ($request === null) {
                return;
            }

            $requestConnectionTokens = self::connectionTokens($request);

            if ($this->upgradeHandlers !== []) {
                $upgradeHandler = $this->resolveUpgrade($request, $requestConnectionTokens);

                if ($upgradeHandler !== null) {
                    $this->handleUpgrade($request, $connection, $reader->takeBuffered(), $upgradeHandler);

                    return;
                }
            }

            if (
                $cleartextHttp2
                && $this->options->http2Enabled
                && \in_array('upgrade', $requestConnectionTokens, true)
                && $this->isH2cUpgradeRequest($request, $requestConnectionTokens)
            ) {
                $this->handleH2cUpgrade($request, $connection, $reader);

                return;
            }

            try {
                $close = (bool) $this->runInRequestScope(
                    function () use ($request, $connection, $requestConnectionTokens): bool {
                        $response = $this->dispatch($request);

                        return ResponseSerializer::send(
                            $response,
                            $this->options,
                            $connection,
                            $request->getMethod(),
                            $request->getProtocolVersion(),
                            $requestConnectionTokens,
                            $request,
                        );
                    },
                );
            } catch (ConnectionClosedException | TimeoutException | LimitExceededException) {
                return;
            } catch (Throwable) {
                return;
            }

            if ($close) {
                return;
            }

            $requestBody = $request->getBody();

            if ($requestBody instanceof Http1BodyStream && !$requestBody->eof()) {
                // Never drain an unfinished request body indefinitely: close the connection instead.
                $connection->close();

                return;
            }
        }
    }

    private function prefaceTimeout(): float
    {
        $keepAlive = $this->options->keepAliveTimeout;
        $header = $this->options->requestHeaderTimeout;

        if ($keepAlive > 0.0 && $header > 0.0) {
            return \min($keepAlive, $header);
        }

        return $keepAlive > 0.0 ? $keepAlive : $header;
    }

    private function handleTlsHttp2(Connection $connection, ConnectionReader $reader): void
    {
        try {
            $isPreface = $reader->peekPrefix(
                ConnectionPreface::BYTES,
                $this->prefaceTimeout(),
            );
        } catch (ConnectionClosedException | TimeoutException | LimitExceededException) {
            return;
        }

        if (!$isPreface) {
            $this->sendHttp2PrefaceError($connection);

            return;
        }

        try {
            $reader->readExact(\strlen(ConnectionPreface::BYTES));
        } catch (Throwable) {
            return;
        }

        $this->startHttp2Connection($connection, $reader->takeBuffered());
    }

    private function startHttp2Connection(Connection $connection, string $buffered): void
    {
        $handler = $this->webTransportHandler;

        if ($handler !== null) {
            $handler($connection, $buffered);

            return;
        }

        $this->runHttp2($connection, $buffered, false);
    }

    private function sendHttp2PrefaceError(Connection $connection): void
    {
        try {
            $frame = GoAway::encode(0, ErrorCode::PROTOCOL_ERROR, 'Invalid HTTP/2 connection preface');
            $connection->write(FrameCodec::encode($frame));
        } catch (Throwable) {
        }
    }

    private function runHttp2(
        Connection $connection,
        string $buffered,
        bool $prefaceExpected,
        ?string $settingsPayload = null,
        ?ServerRequestInterface $upgradeRequest = null,
    ): void {
        $pushHandler = $this->pushHandler === null
            ? null
            : function (ServerRequestInterface $request): iterable {
                /** @var callable(ServerRequestInterface): mixed $handler */
                $handler = $this->pushHandler;

                $result = $handler($request);

                return \is_iterable($result) ? $result : [];
            };

        $http2 = new Http2Connection(
            $connection,
            $this->options,
            fn (ServerRequestInterface $request): ResponseInterface => $this->dispatch($request),
            $pushHandler,
            requestScope: $this->requestScope,
        );
        $http2->run($buffered, $prefaceExpected, $settingsPayload, $upgradeRequest);
    }

    /**
     * @param list<string> $connectionTokens
     */
    private function isH2cUpgradeRequest(ServerRequestInterface $request, array $connectionTokens): bool
    {
        if (!\in_array('upgrade', $connectionTokens, true)) {
            return false;
        }

        foreach ($request->getHeader('Upgrade') as $line) {
            foreach (\explode(',', $line) as $part) {
                if (\strtolower(\trim($part)) === 'h2c') {
                    return true;
                }
            }
        }

        return false;
    }

    private function handleH2cUpgrade(
        ServerRequestInterface $request,
        Connection $connection,
        ConnectionReader $reader,
    ): void {
        try {
            if ($request->getProtocolVersion() !== '1.1') {
                throw new HttpException(400, 'HTTP/2 upgrade requires HTTP/1.1');
            }

            $settingsValues = $request->getHeader('HTTP2-Settings');

            if (\count($settingsValues) !== 1) {
                throw new HttpException(400, 'HTTP2-Settings header is required');
            }

            $settingsPayload = self::decodeHttp2Settings($settingsValues[0]);

            try {
                Settings::fromFrame(new Frame(FrameType::SETTINGS->value, 0, 0, $settingsPayload));
            } catch (ProtocolException) {
                throw new HttpException(400, 'Invalid HTTP2-Settings payload');
            }

            $requestBody = $request->getBody();

            if ($requestBody instanceof Http1BodyStream) {
                $rawBody = $requestBody->getContents();
                $request = $request->withBody(new Stream($rawBody));
            }
        } catch (HttpException $error) {
            $this->sendParserError($connection, $error);

            return;
        } catch (Throwable) {
            $this->sendParserError($connection, new HttpException(400));

            return;
        }

        try {
            $connection->write("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n");
        } catch (Throwable) {
            return;
        }

        $upgradeRequest = $this->rebuildHttp2Request($request);
        $buffered = $reader->takeBuffered();
        $this->runHttp2($connection, $buffered, true, $settingsPayload, $upgradeRequest);
    }

    private static function decodeHttp2Settings(string $encoded): string
    {
        $encoded = \trim($encoded);

        if ($encoded === '') {
            return '';
        }

        if (\preg_match('/^[A-Za-z0-9_-]*={0,2}$/D', $encoded) !== 1) {
            throw new HttpException(400, 'Invalid HTTP2-Settings header encoding');
        }

        $encoded = \rtrim($encoded, '=');
        $normalized = \strtr($encoded, '-_', '+/');
        $padding = (4 - (\strlen($normalized) % 4)) % 4;
        $decoded = \base64_decode($normalized . \str_repeat('=', $padding), true);

        if ($decoded === false) {
            throw new HttpException(400, 'Invalid HTTP2-Settings header encoding');
        }

        if (\strlen($decoded) % 6 !== 0) {
            throw new HttpException(400, 'Invalid HTTP2-Settings payload length');
        }

        return $decoded;
    }

    private function rebuildHttp2Request(ServerRequestInterface $request): ServerRequestInterface
    {
        $serverParams = $request->getServerParams();
        $serverParams['SERVER_PROTOCOL'] = 'HTTP/2.0';

        if (\method_exists($request, 'getHeaderMap')) {
            $headers = $request->getHeaderMap();
        } else {
            $headers = [];

            foreach ($request->getHeaders() as $name => $values) {
                $headers[\strtolower($name)] = ['name' => $name, 'values' => $values];
            }
        }

        $http2Request = ServerRequest::fromTrustedParts(
            $request->getMethod(),
            $request->getUri(),
            $headers,
            $request->getBody(),
            '2.0',
            $serverParams,
        );

        if ($request->getCookieParams() !== []) {
            $http2Request = $http2Request->withCookieParams($request->getCookieParams());
        }

        if ($request->getParsedBody() !== null) {
            $http2Request = $http2Request->withParsedBody($request->getParsedBody());
        }

        if ($request->getUploadedFiles() !== []) {
            $http2Request = $http2Request->withUploadedFiles($request->getUploadedFiles());
        }

        return $http2Request;
    }

    private function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $incoming = $request;
        $context = new RequestContext($request);
        $request = $request->withAttribute(RequestContext::class, $context);

        $this->publishLifecycleEvent(new RequestReceived($incoming));

        try {
            $response = $this->getDispatcher()->handle($request);
        } catch (Throwable $error) {
            $this->recordRequestError($context, $error);
            $response = $this->resolvePipelineError($error, $context->getRequest());
        }

        if ($response->hasHeader(self::ERROR_RESPONSE_HEADER)) {
            $response = $response->withoutHeader(self::ERROR_RESPONSE_HEADER);
        }

        $eventRequest = $context->getRequest();

        if ($eventRequest->getAttribute(RequestContext::class) !== null) {
            $eventRequest = $eventRequest->withoutAttribute(RequestContext::class);
        }

        $error = $this->takeRequestError($context);

        if ($error !== null) {
            $this->publishLifecycleEvent(new RequestFailed($eventRequest, $error, $response));
        }

        $this->publishLifecycleEvent(new RequestHandled($eventRequest, $response));

        return $response;
    }

    private function publishLifecycleEvent(object $event): void
    {
        if ($this->eventDispatcher === null) {
            return;
        }

        try {
            $this->eventDispatcher->dispatch($event);
        } catch (Throwable) {
        }
    }

    private function recordRequestError(RequestContext $context, Throwable $error): void
    {
        $this->requestErrors ??= new \WeakMap();
        $this->requestErrors[$context] = $error;
    }

    private function takeRequestError(RequestContext $context): ?Throwable
    {
        if ($this->requestErrors === null || !isset($this->requestErrors[$context])) {
            return null;
        }

        $error = $this->requestErrors[$context];
        unset($this->requestErrors[$context]);

        return $error;
    }

    private function getDispatcher(): RequestHandlerInterface
    {
        if ($this->dispatcher !== null) {
            return $this->dispatcher;
        }

        $handler = $this->handler;

        if ($handler instanceof RequestHandlerInterface) {
            $pipeline = $handler;
        } elseif ($handler !== null) {
            $pipeline = new CallableHandler($handler);
        } else {
            $pipeline = new CallableHandler(
                static fn (): ResponseInterface => new Response(
                    404,
                    ['Content-Type' => 'text/plain'],
                    'Not Found',
                ),
            );
        }

        $this->dispatcher = $this->wrapPipeline($pipeline);

        return $this->dispatcher;
    }

    /**
     * Wraps a terminal handler with the configured middleware and per-layer
     * error boundaries. Used by regular HTTP dispatch and by upgrade
     * handshakes, so middleware post-processing also sees upgrade responses.
     */
    private function wrapPipeline(RequestHandlerInterface $handler): RequestHandlerInterface
    {
        $resolver = fn (Throwable $error, ServerRequestInterface $request): ResponseInterface => $this->resolvePipelineError(
            $error,
            $request,
        );
        $pipeline = new ErrorHandlingHandler($handler, $resolver);

        for ($index = \count($this->middlewares) - 1; $index >= 0; $index--) {
            $middleware = $this->middlewares[$index];
            $normalized = $middleware instanceof MiddlewareInterface
                ? $middleware
                : new CallableMiddleware($middleware);

            $pipeline = new ErrorHandlingHandler(
                new MiddlewareHandler($normalized, $pipeline),
                $resolver,
            );
        }

        return $pipeline;
    }

    private function resolvePipelineError(Throwable $error, ServerRequestInterface $request): ResponseInterface
    {
        $context = $request->getAttribute(RequestContext::class);

        if ($context instanceof RequestContext) {
            $this->recordRequestError($context, $error);
            $request = $context->getRequest();
        }

        $request = $request->withoutAttribute(RequestContext::class);

        $response = $this->resolveErrorResponse($error, $request);

        return $response->withHeader(self::ERROR_RESPONSE_HEADER, '1');
    }

    private function runInRequestScope(callable $callback): mixed
    {
        $scope = $this->requestScope;

        if ($scope === null) {
            return $callback();
        }

        return $scope->run($callback);
    }

    private function resolveErrorResponse(Throwable $error, ?ServerRequestInterface $request): ResponseInterface
    {
        if ($error instanceof HttpException) {
            $status = $error->getStatusCode();

            return new Response(
                $status,
                ['Content-Type' => 'text/plain', 'Connection' => 'close'],
                ReasonPhrases::get($status),
            );
        }

        $handler = $this->errorHandler;

        if ($handler !== null) {
            try {
                $result = $handler($error, $request);

                while ($result instanceof Future) {
                    $result = await($result);
                }

                if ($result instanceof ResponseInterface) {
                    return $result;
                }
            } catch (Throwable) {
            }

            if ($this->errorRenderer !== null) {
                return $this->errorRenderer->render($error, $request, $this->errorDebug);
            }

            if ($this->shouldUseProblemDetails($error, $request)) {
                return $this->exceptionMapper->toResponse($error, $this->errorDebug);
            }

            return new Response(500, ['Content-Type' => 'text/plain'], 'Internal Server Error');
        }

        if ($this->errorRenderer !== null) {
            return $this->errorRenderer->render($error, $request, $this->errorDebug);
        }

        if ($this->shouldUseProblemDetails($error, $request)) {
            return $this->exceptionMapper->toResponse($error, $this->errorDebug);
        }

        return new Response(500, ['Content-Type' => 'text/plain'], 'Internal Server Error');
    }

    private function shouldUseProblemDetails(Throwable $error, ?ServerRequestInterface $request): bool
    {
        if ($this->problemDetails) {
            return true;
        }

        if ($error instanceof \Renesans\Http\Exception\HttpException) {
            return true;
        }

        if ($this->exceptionMapper->statusFor($error) !== 500) {
            return true;
        }

        if ($request !== null) {
            $accept = \strtolower($request->getHeaderLine('Accept'));

            if (
                \str_contains($accept, 'application/problem+json')
                || \str_contains($accept, 'application/json')
                || \str_contains($accept, '+json')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $connectionTokens
     * @return callable(UpgradeContext): void|UpgradeHandlerInterface|null
     */
    private function resolveUpgrade(ServerRequestInterface $request, array $connectionTokens): callable|UpgradeHandlerInterface|null
    {
        $upgradeHeaders = $request->getHeader('Upgrade');

        if ($upgradeHeaders === []) {
            return null;
        }

        if (!\in_array('upgrade', $connectionTokens, true)) {
            return null;
        }

        foreach ($upgradeHeaders as $line) {
            foreach (\explode(',', $line) as $part) {
                $protocol = \strtolower(\trim($part));

                if ($protocol !== '' && isset($this->upgradeHandlers[$protocol])) {
                    return $this->upgradeHandlers[$protocol];
                }
            }
        }

        return null;
    }

    /**
     * @param callable(UpgradeContext): void|UpgradeHandlerInterface $handler
     */
    private function handleUpgrade(
        ServerRequestInterface $request,
        Connection $connection,
        string $bufferedData,
        callable|UpgradeHandlerInterface $handler,
    ): void {
        $legacyContext = null;
        $upgradeContext = null;
        $responseSent = false;

        try {
            $this->runInRequestScope(function () use (
                $request,
                $connection,
                $bufferedData,
                $handler,
                &$legacyContext,
                &$upgradeContext,
                &$responseSent,
            ): void {
                if ($handler instanceof UpgradeHandlerInterface) {
                    $terminator = new CallableHandler(function (ServerRequestInterface $pipelineRequest) use (
                        $handler,
                        $connection,
                        $bufferedData,
                        &$upgradeContext,
                    ): ResponseInterface {
                        $upgradeContext = new UpgradeContext(
                            $pipelineRequest,
                            $connection,
                            $bufferedData,
                            $this->options->includeDateHeader,
                        );

                        return $handler->handleUpgrade($pipelineRequest, $upgradeContext);
                    });

                    [$response] = $this->runUpgradePipeline($request, $terminator);
                    $response = $response->withoutHeader(self::ERROR_RESPONSE_HEADER);

                    if ($response->getStatusCode() === 101) {
                        $responseSent = true;
                        $this->sendUpgradeResponse($response, $request, $connection);

                        if ($upgradeContext !== null) {
                            foreach ($upgradeContext->takeAfterUpgradeHandlers() as $callback) {
                                $callback($connection);
                            }
                        }

                        return;
                    }

                    $responseSent = true;
                    $this->sendUpgradeResponse(
                        $response->withHeader('Connection', 'close'),
                        $request,
                        $connection,
                    );

                    return;
                }

                $sentinel = new Response(101, [self::UPGRADE_CONTINUE_HEADER => '1']);
                $terminator = new CallableHandler(
                    static fn (ServerRequestInterface $pipelineRequest): ResponseInterface => $sentinel,
                );
                [$response, $finalRequest] = $this->runUpgradePipeline($request, $terminator);

                if (!$response->hasHeader(self::UPGRADE_CONTINUE_HEADER)) {
                    $response = $response->withoutHeader(self::ERROR_RESPONSE_HEADER);
                    $responseSent = true;
                    $this->sendUpgradeResponse(
                        $response->withHeader('Connection', 'close'),
                        $request,
                        $connection,
                    );

                    return;
                }

                $decorated = $response
                    ->withoutHeader(self::UPGRADE_CONTINUE_HEADER)
                    ->withoutHeader(self::ERROR_RESPONSE_HEADER);
                $legacyContext = new UpgradeContext(
                    $finalRequest,
                    $connection,
                    $bufferedData,
                    $this->options->includeDateHeader,
                    $decorated,
                );

                $handler($legacyContext);

                if ($legacyContext->isAccepted()) {
                    $responseSent = true;
                }
            });
        } catch (Throwable $error) {
            if ($legacyContext !== null) {
                $response = $this->resolveErrorResponse($error, $legacyContext->getRequest());

                if (!$legacyContext->isAccepted() && !$connection->isClosed()) {
                    try {
                        $this->sendUpgradeResponse(
                            $legacyContext->applyMiddlewareHeaders($response),
                            $legacyContext->getRequest(),
                            $connection,
                        );
                    } catch (Throwable) {
                    }
                }

                return;
            }

            if ($responseSent || $connection->isClosed()) {
                return;
            }

            $response = $this->resolveErrorResponse($error, $request);

            try {
                $this->sendUpgradeResponse(
                    $response->withHeader('Connection', 'close'),
                    $request,
                    $connection,
                );
            } catch (Throwable) {
            }
        }
    }

    /**
     * Runs the configured middleware around a terminal upgrade handler.
     *
     * @return array{ResponseInterface, ServerRequestInterface} response and the
     *         request as last seen inside the pipeline (with middleware attributes/headers)
     */
    private function runUpgradePipeline(
        ServerRequestInterface $request,
        RequestHandlerInterface $terminator,
    ): array {
        $context = new RequestContext($request);
        $pipelineRequest = $request->withAttribute(RequestContext::class, $context);

        try {
            $response = $this->wrapPipeline($terminator)->handle($pipelineRequest);
        } catch (Throwable $error) {
            $response = $this->resolvePipelineError($error, $context->getRequest());
        }

        $finalRequest = $context->getRequest();

        if ($finalRequest->getAttribute(RequestContext::class) !== null) {
            $finalRequest = $finalRequest->withoutAttribute(RequestContext::class);
        }

        $this->takeRequestError($context);

        return [$response, $finalRequest];
    }

    private function sendUpgradeResponse(
        ResponseInterface $response,
        ServerRequestInterface $request,
        Connection $connection,
    ): void {
        ResponseSerializer::send(
            $response,
            $this->options,
            $connection,
            $request->getMethod(),
            $request->getProtocolVersion(),
            self::connectionTokens($request),
            $request,
        );
    }

    private function sendParserError(Connection $connection, HttpException $error): void
    {
        try {
            ResponseSerializer::sendError(
                $error->getStatusCode(),
                $error->getHeaders(),
                $connection,
                $this->options,
            );
        } catch (Throwable) {
        }
    }

    /**
     * @return list<string>
     */
    private static function connectionTokens(ServerRequestInterface $request): array
    {
        if ($request instanceof ServerRequest) {
            $headerMap = $request->getHeaderMap();
            $values = $headerMap['connection']['values'] ?? [];
        } elseif (\method_exists($request, 'getHeaderMap')) {
            /** @var array<string, array{name: string, values: list<string>}> $headerMap */
            $headerMap = $request->getHeaderMap();
            $values = $headerMap['connection']['values'] ?? [];
        } else {
            $values = $request->getHeader('Connection');
        }

        if ($values === []) {
            return [];
        }

        $tokens = [];

        foreach ($values as $value) {
            if (!\str_contains($value, ',')) {
                $token = \strtolower(\trim($value));

                if ($token !== '') {
                    $tokens[] = $token;
                }

                continue;
            }

            foreach (\explode(',', $value) as $part) {
                $token = \strtolower(\trim($part));

                if ($token !== '') {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }
}
