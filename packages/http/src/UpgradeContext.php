<?php

declare(strict_types=1);

namespace Renesans\Http;

use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Internal\ResponseSerializer;
use Renesans\Server\Connection;

final class UpgradeContext
{
    /**
     * Headers that describe the upgrade/HTTP framing itself and must never be
     * copied from the synthetic middleware response onto the handshake reply.
     *
     * @var array<string, true>
     */
    private const array TRANSPORT_HEADERS = [
        'connection' => true,
        'upgrade' => true,
        'content-length' => true,
        'content-type' => true,
        'transfer-encoding' => true,
        'date' => true,
        'trailer' => true,
        'te' => true,
        'sec-websocket-accept' => true,
        'sec-websocket-protocol' => true,
        'sec-websocket-version' => true,
        'sec-websocket-key' => true,
        'sec-websocket-extensions' => true,
    ];

    private bool $accepted = false;

    /** @var list<callable(Connection): void> */
    private array $afterUpgrade = [];

    /**
     * @internal
     */
    public function __construct(
        private readonly ServerRequestInterface $request,
        private readonly Connection $connection,
        private readonly string $bufferedData,
        private readonly bool $includeDateHeader = true,
        private readonly ?ResponseInterface $middlewareResponse = null,
    ) {
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function getBufferedData(): string
    {
        return $this->bufferedData;
    }

    /**
     * Legacy raw-upgrade API: immediately serializes the response. In a
     * middleware-aware {@see UpgradeHandlerInterface} handler return a
     * response from handleUpgrade() instead, so middleware can post-process it.
     *
     * Headers added by middleware around the handshake are merged into the
     * response (protocol/framing headers of the handler take precedence).
     */
    public function accept(ResponseInterface $response): void
    {
        if ($this->accepted) {
            throw new LogicException('Upgrade response has already been sent');
        }

        $this->accepted = true;
        $response = $this->applyMiddlewareHeaders($response);
        $options = new HttpServerOptions(includeDateHeader: $this->includeDateHeader);
        $tokens = [];

        foreach ($this->request->getHeader('Connection') as $value) {
            foreach (\explode(',', $value) as $part) {
                $token = \strtolower(\trim($part));

                if ($token !== '') {
                    $tokens[] = $token;
                }
            }
        }

        ResponseSerializer::send(
            $response,
            $options,
            $this->connection,
            $this->request->getMethod(),
            $this->request->getProtocolVersion(),
            $tokens,
        );
    }

    public function isAccepted(): bool
    {
        return $this->accepted;
    }

    /**
     * Registers a continuation for middleware-aware upgrade handlers. It runs
     * after the 101 response has been sent and the connection has been handed
     * over, inside the same request scope as the handshake.
     *
     * @param callable(Connection): void $callback
     */
    public function afterUpgrade(callable $callback): void
    {
        $this->afterUpgrade[] = $callback;
    }

    /**
     * @internal
     * @return list<callable(Connection): void>
     */
    public function takeAfterUpgradeHandlers(): array
    {
        $handlers = $this->afterUpgrade;
        $this->afterUpgrade = [];

        return $handlers;
    }

    /**
     * Applies response headers added by middleware around the upgrade
     * handshake to a handler-produced response.
     *
     * @internal
     */
    public function applyMiddlewareHeaders(ResponseInterface $response): ResponseInterface
    {
        if ($this->middlewareResponse === null) {
            return $response;
        }

        foreach ($this->middlewareResponse->getHeaders() as $name => $values) {
            $key = \strtolower($name);

            if ($values === [] || isset(self::TRANSPORT_HEADERS[$key])) {
                continue;
            }

            if ($key === 'set-cookie') {
                foreach ($values as $value) {
                    $response = $response->withAddedHeader($name, $value);
                }

                continue;
            }

            $response = $response->withHeader($name, $values);
        }

        return $response;
    }
}
