<?php

declare(strict_types=1);

namespace Renesans\Http;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Internal\ConnectionReader;
use Renesans\Http\Internal\Http1BodyStream;
use Renesans\Http\Internal\Http2Connection;
use Renesans\Http\Internal\HttpException;
use Renesans\Http\Internal\HttpRequestParser;
use Renesans\Http\Internal\ResponseResolver;
use Renesans\Http\Internal\ResponseSerializer;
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
    private readonly TcpServer $server;

    private readonly HttpServerOptions $options;

    /** @var RequestHandlerInterface|callable|null */
    private mixed $handler = null;

    /** @var list<MiddlewareInterface|callable> */
    private array $middlewares = [];

    private ?MiddlewareDispatcher $dispatcher = null;

    /** @var callable(Throwable, ?ServerRequestInterface): mixed|null */
    private mixed $errorHandler = null;

    /** @var array<string, callable(UpgradeContext): void> */
    private array $upgradeHandlers = [];

    /** @var (callable(ServerRequestInterface): iterable<PushRequest>)|null */
    private mixed $pushHandler = null;

    public function __construct(
        string $address = '127.0.0.1:0',
        ?ServerOptions $serverOptions = null,
        ?EventLoop $loop = null,
        ?HttpServerOptions $options = null,
    ) {
        $this->options = $options ?? new HttpServerOptions();
        $this->server = new TcpServer($address, $serverOptions, $loop ?? Loop::get());
        $this->server->onConnection($this->handleConnection(...));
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

    public function onUpgrade(string $protocol, callable $handler): self
    {
        $normalized = \strtolower(\trim($protocol));

        if ($normalized === '') {
            throw new InvalidArgumentException('Upgrade protocol must not be empty');
        }

        $this->upgradeHandlers[$normalized] = $handler;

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
                            $this->options->keepAliveTimeout > 0.0 ? $this->options->keepAliveTimeout : 0.0,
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

                        $this->runHttp2($connection, $reader->takeBuffered(), false);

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

            $response = $this->dispatch($request);

            try {
                $close = ResponseSerializer::send(
                    $response,
                    $this->options,
                    $connection,
                    $request->getMethod(),
                    $request->getProtocolVersion(),
                    $requestConnectionTokens,
                    $request,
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

            if ($requestBody instanceof Http1BodyStream) {
                try {
                    $requestBody->drain();
                } catch (Throwable) {
                    return;
                }
            }
        }
    }

    private function handleTlsHttp2(Connection $connection, ConnectionReader $reader): void
    {
        try {
            $isPreface = $reader->peekPrefix(
                ConnectionPreface::BYTES,
                $this->options->keepAliveTimeout > 0.0 ? $this->options->keepAliveTimeout : 0.0,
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

        $this->runHttp2($connection, $reader->takeBuffered(), false);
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

        return $http2Request;
    }

    private function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        try {
            if ($this->dispatcher === null && $this->middlewares === []) {
                $handler = $this->handler;

                if ($handler === null) {
                    return new Response(404, ['Content-Type' => 'text/plain'], 'Not Found');
                }

                if ($handler instanceof RequestHandlerInterface) {
                    return $handler->handle($request);
                }

                return ResponseResolver::resolve($handler($request));
            }

            return $this->getDispatcher()->handle($request);
        } catch (HttpException $error) {
            $status = $error->getStatusCode();

            return new Response(
                $status,
                ['Content-Type' => 'text/plain', 'Connection' => 'close'],
                ReasonPhrases::get($status),
            );
        } catch (Throwable $error) {
            return $this->resolveErrorResponse($error, $request);
        }
    }

    private function getDispatcher(): MiddlewareDispatcher
    {
        if ($this->dispatcher !== null) {
            return $this->dispatcher;
        }

        $base = $this->handler ?? static fn (): ResponseInterface => new Response(
            404,
            ['Content-Type' => 'text/plain'],
            'Not Found',
        );

        $dispatcher = new MiddlewareDispatcher($base);

        if ($this->middlewares !== []) {
            $dispatcher = $dispatcher->withMiddleware(...$this->middlewares);
        }

        $this->dispatcher = $dispatcher;

        return $dispatcher;
    }

    private function resolveErrorResponse(Throwable $error, ?ServerRequestInterface $request): ResponseInterface
    {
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
        }

        return new Response(500, ['Content-Type' => 'text/plain'], 'Internal Server Error');
    }

    /**
     * @param list<string> $connectionTokens
     * @return callable(UpgradeContext): void|null
     */
    private function resolveUpgrade(ServerRequestInterface $request, array $connectionTokens): ?callable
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
     * @param callable(UpgradeContext): void $handler
     */
    private function handleUpgrade(
        ServerRequestInterface $request,
        Connection $connection,
        string $bufferedData,
        callable $handler,
    ): void {
        $context = new UpgradeContext(
            $request,
            $connection,
            $bufferedData,
            $this->options->includeDateHeader,
        );

        try {
            $handler($context);
        } catch (Throwable $error) {
            $response = $this->resolveErrorResponse($error, $request);

            if (!$context->isAccepted() && !$connection->isClosed()) {
                try {
                    ResponseSerializer::send(
                        $response,
                        $this->options,
                        $connection,
                        $request->getMethod(),
                        $request->getProtocolVersion(),
                        self::connectionTokens($request),
                        $request,
                    );
                } catch (Throwable) {
                }
            }
        }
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
