<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Internal\ConnectionReader;
use Renesans\Http\Internal\Http1BodyStream;
use Renesans\Http\Internal\HttpException;
use Renesans\Http\Internal\HttpRequestParser;
use Renesans\Http\Internal\ResponseSerializer;
use Renesans\Server\Connection;
use Renesans\Server\Exception\ConnectionClosedException;
use Renesans\Server\Exception\LimitExceededException;
use Renesans\Server\Exception\TimeoutException;
use Throwable;

/**
 * Handles a single connection: TLS ALPN HTTP/2 dispatch, cleartext HTTP/2
 * preface detection, HTTP/1.1 request loop, upgrade routing and h2c upgrade.
 *
 * @internal
 */
final class HttpConnectionHandler
{
    public function __construct(
        private readonly HttpServerOptions $options,
        private readonly ServerRequestDispatcher $dispatcher,
        private readonly Http2ConnectionRunner $http2,
        private readonly ConnectionPrefaceDetector $preface,
        private readonly H2cUpgradeNegotiator $h2c,
        private readonly UpgradeHandlerRegistry $upgradeHandlers,
        private readonly UpgradeHandshakeProcessor $upgradeProcessor,
        private readonly RequestScopeRunner $scope,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function setLogger(?LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function handle(Connection $connection): void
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
                        $preface = $this->preface->peek($reader);
                    } catch (ConnectionClosedException | TimeoutException | LimitExceededException) {
                        return;
                    }

                    if ($preface) {
                        try {
                            $this->preface->consume($reader);
                        } catch (Throwable) {
                            return;
                        }

                        $this->http2->serve($connection, $reader->takeBuffered());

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

            $requestConnectionTokens = ConnectionTokens::from($request);

            if (!$this->upgradeHandlers->isEmpty()) {
                $upgradeHandler = $this->upgradeHandlers->resolve($request, $requestConnectionTokens);

                if ($upgradeHandler !== null) {
                    $this->upgradeProcessor->handle($request, $connection, $reader->takeBuffered(), $upgradeHandler);

                    return;
                }
            }

            if (
                $cleartextHttp2
                && $this->options->http2Enabled
                && \in_array('upgrade', $requestConnectionTokens, true)
                && $this->h2c->isUpgradeRequest($request, $requestConnectionTokens)
            ) {
                $this->handleH2cUpgrade($request, $connection, $reader);

                return;
            }

            try {
                if ($this->scope->getScope() === null) {
                    $close = $this->dispatchRequest($request, $connection, $requestConnectionTokens);
                } else {
                    $close = (bool) $this->scope->run(
                        fn (): bool => $this->dispatchRequest($request, $connection, $requestConnectionTokens),
                    );
                }
            } catch (ConnectionClosedException | TimeoutException | LimitExceededException) {
                return;
            } catch (Throwable $error) {
                $this->logger?->error('HTTP/1 request dispatch failed', ['exception' => $error]);

                try {
                    $response = $this->dispatcher->dispatchError($error, $request);
                    ResponseSerializer::send(
                        $response,
                        $this->options,
                        $connection,
                        $request->getMethod(),
                        $request->getProtocolVersion(),
                        ['close'],
                        $request,
                    );
                } catch (Throwable $error) {
                    \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
                }

                return;
            }

            if ($close) {
                return;
            }

            $requestBody = $request->getBody();

            if ($requestBody instanceof Http1BodyStream && !$requestBody->isComplete()) {
                $connection->close();

                return;
            }
        }
    }

    /**
     * @param list<string> $requestConnectionTokens
     */
    private function dispatchRequest(
        ServerRequestInterface $request,
        Connection $connection,
        array $requestConnectionTokens,
    ): bool {
        $response = $this->dispatcher->dispatch($request);

        try {
            return ResponseSerializer::send(
                $response,
                $this->options,
                $connection,
                $request->getMethod(),
                $request->getProtocolVersion(),
                $requestConnectionTokens,
                $request,
            );
        } catch (Throwable $error) {
            $this->logger?->error('HTTP/1 response serialization failed', ['exception' => $error]);

            return true;
        }
    }

    private function handleTlsHttp2(Connection $connection, ConnectionReader $reader): void
    {
        try {
            $isPreface = $this->preface->peek($reader);
        } catch (ConnectionClosedException | TimeoutException | LimitExceededException) {
            return;
        }

        if (!$isPreface) {
            $this->preface->sendProtocolError($connection);

            return;
        }

        try {
            $this->preface->consume($reader);
        } catch (Throwable) {
            return;
        }

        $this->http2->serve($connection, $reader->takeBuffered());
    }

    private function handleH2cUpgrade(
        ServerRequestInterface $request,
        Connection $connection,
        ConnectionReader $reader,
    ): void {
        try {
            $upgrade = $this->h2c->negotiate($request);
        } catch (HttpException $error) {
            $this->sendParserError($connection, $error);

            return;
        } catch (Throwable) {
            $this->sendParserError($connection, new HttpException(400));

            return;
        }

        try {
            $connection->write($upgrade->switchingProtocolsResponse());
        } catch (Throwable) {
            return;
        }

        $buffered = $reader->takeBuffered();
        $this->http2->runBuiltIn(
            $connection,
            $buffered,
            true,
            $upgrade->settingsPayload,
            $upgrade->request,
        );
    }

    private function sendParserError(Connection $connection, HttpException $error): void
    {
        try {
            $response = $this->dispatcher->dispatchError($error, null);
            $close = ResponseSerializer::send(
                $response,
                $this->options,
                $connection,
                'GET',
                '1.1',
                ['close'],
            );

            if ($close) {
                $connection->close();
            }
        } catch (Throwable $sendError) {
            $this->logger?->warning('Failed to send HTTP/1 parser error response', ['exception' => $sendError]);

            try {
                ResponseSerializer::sendError(
                    $error->getStatusCode(),
                    $error->getHeaders(),
                    $connection,
                    $this->options,
                );
            } catch (Throwable $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }
        }
    }
}
