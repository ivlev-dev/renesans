<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Internal\CallableHandler;
use Renesans\Http\Internal\ResponseSerializer;
use Renesans\Http\Message\Response;
use Renesans\Http\UpgradeContext;
use Renesans\Http\UpgradeHandlerInterface;
use Renesans\Server\Connection;
use Throwable;

/**
 * Executes the upgrade handshake for both legacy UpgradeContext handlers and
 * middleware-aware UpgradeHandlerInterface handlers.
 *
 * @internal
 */
final class UpgradeHandshakeProcessor
{
    public function __construct(
        private readonly HttpServerOptions $options,
        private readonly UpgradePipelineRunner $pipeline,
        private readonly ErrorResponseFactory $errors,
        private readonly RequestScopeRunner $scope,
    ) {
    }

    /**
     * @param callable(UpgradeContext): void|UpgradeHandlerInterface $handler
     */
    public function handle(
        ServerRequestInterface $request,
        Connection $connection,
        string $bufferedData,
        callable|UpgradeHandlerInterface $handler,
    ): void {
        $legacyContext = null;
        $upgradeContext = null;
        $responseSent = false;

        try {
            $this->scope->run(function () use (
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

                    [$response] = $this->pipeline->run($request, $terminator);
                    $response = $response->withoutHeader(InternalResponseHeaders::ERROR_RESPONSE);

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

                $sentinel = new Response(101, [InternalResponseHeaders::UPGRADE_CONTINUE => '1']);
                $terminator = new CallableHandler(
                    static fn (ServerRequestInterface $pipelineRequest): ResponseInterface => $sentinel,
                );
                [$response, $finalRequest] = $this->pipeline->run($request, $terminator);

                if (!$response->hasHeader(InternalResponseHeaders::UPGRADE_CONTINUE)) {
                    $response = $response->withoutHeader(InternalResponseHeaders::ERROR_RESPONSE);
                    $responseSent = true;
                    $this->sendUpgradeResponse(
                        $response->withHeader('Connection', 'close'),
                        $request,
                        $connection,
                    );

                    return;
                }

                $decorated = $response
                    ->withoutHeader(InternalResponseHeaders::UPGRADE_CONTINUE)
                    ->withoutHeader(InternalResponseHeaders::ERROR_RESPONSE);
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
                $response = $this->errors->resolve($error, $legacyContext->getRequest());

                if (!$legacyContext->isAccepted() && !$connection->isClosed()) {
                    try {
                        $this->sendUpgradeResponse(
                            $legacyContext->applyMiddlewareHeaders($response),
                            $legacyContext->getRequest(),
                            $connection,
                        );
                    } catch (Throwable) {
                        // Best-effort upgrade error response; the connection is closing anyway.
                    }
                }

                return;
            }

            if ($responseSent || $connection->isClosed()) {
                return;
            }

            $response = $this->errors->resolve($error, $request);

            try {
                $this->sendUpgradeResponse(
                    $response->withHeader('Connection', 'close'),
                    $request,
                    $connection,
                );
            } catch (Throwable) {
                // Best-effort upgrade error response; the connection is closing anyway.
            }
        }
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
            ConnectionTokens::from($request),
            $request,
        );
    }
}
