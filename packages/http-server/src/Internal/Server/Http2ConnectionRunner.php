<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Internal\Http2Connection;
use Renesans\Server\Connection;

/**
 * Routes an HTTP/2 connection either to the exclusive WebTransport hook or to
 * the built-in PSR HTTP/2 stack, including push handler adaptation.
 *
 * @internal
 */
final class Http2ConnectionRunner
{
    /** @var (callable(ServerRequestInterface): iterable<mixed>)|null */
    private mixed $pushHandler = null;

    /** @var (callable(Connection, string): void)|null */
    private mixed $webTransportHandler = null;

    private ?LoggerInterface $logger;

    /** @var (\Closure(\Throwable, ServerRequestInterface): ResponseInterface)|null */
    private readonly ?\Closure $errorDispatch;

    /**
     * @param \Closure(ServerRequestInterface): ResponseInterface $dispatch
     * @param (callable(\Throwable, ServerRequestInterface): ResponseInterface)|null $errorDispatch
     */
    public function __construct(
        private readonly HttpServerOptions $options,
        private readonly \Closure $dispatch,
        private readonly RequestScopeRunner $scope,
        ?LoggerInterface $logger = null,
        ?callable $errorDispatch = null,
    ) {
        $this->logger = $logger;
        $this->errorDispatch = $errorDispatch === null ? null : \Closure::fromCallable($errorDispatch);
    }

    public function setLogger(?LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function getLogger(): ?LoggerInterface
    {
        return $this->logger;
    }

    /**
     * @param (callable(ServerRequestInterface): iterable<mixed>)|null $handler
     */
    public function setPushHandler(?callable $handler): void
    {
        $this->pushHandler = $handler;
    }

    /**
     * @param callable(Connection, string): void $handler
     */
    public function setWebTransportHandler(callable $handler): void
    {
        $this->webTransportHandler = $handler;
    }

    public function serve(Connection $connection, string $buffered): void
    {
        $handler = $this->webTransportHandler;

        if ($handler !== null) {
            $handler($connection, $buffered);

            return;
        }

        $this->runBuiltIn($connection, $buffered, false);
    }

    public function runBuiltIn(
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
            $this->dispatch,
            $pushHandler,
            requestScope: $this->scope->getScope(),
            logger: $this->logger,
            errorDispatch: $this->errorDispatch,
        );
        $http2->run($buffered, $prefaceExpected, $settingsPayload, $upgradeRequest);
    }
}
