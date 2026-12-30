<?php

declare(strict_types=1);

namespace Renesans\WebSocket;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\UpgradeContext;
use Renesans\Http\UpgradeHandlerInterface;
use Renesans\Server\Connection;
use Renesans\WebSocket\Internal\Handshake;
use Renesans\WebSocket\Internal\ServerTransport;

final class WebSocketServer implements UpgradeHandlerInterface
{
    /** @var list<callable(WebSocketConnection): void> */
    private array $handlers = [];

    /** @var list<callable(ServerRequestInterface): ?ResponseInterface> */
    private array $handshakeHandlers = [];

    public function __construct(
        private readonly WebSocketOptions $options = new WebSocketOptions(),
    ) {
    }

    public function attach(HttpServer $http): self
    {
        $http->onUpgrade('websocket', $this);

        return $this;
    }

    public function onConnection(callable $handler): self
    {
        $this->handlers[] = $handler;

        return $this;
    }

    /**
     * Registers a pre-upgrade validator/authenticator. Return a response (for example 401 or 403)
     * to reject the handshake before the 101 response is sent; return null to allow it.
     *
     * @param callable(ServerRequestInterface): ?ResponseInterface $handler
     */
    public function onHandshake(callable $handler): self
    {
        $this->handshakeHandlers[] = $handler;

        return $this;
    }

    public function getOptions(): WebSocketOptions
    {
        return $this->options;
    }

    /**
     * Middleware-aware handshake handler. Runs inside HttpServer's PSR-15
     * pipeline, so global middleware can reject or modify the upgrade request
     * before the 101 response is sent.
     */
    public function handleUpgrade(ServerRequestInterface $request, UpgradeContext $context): ResponseInterface
    {
        if (\strtoupper($request->getMethod()) !== 'GET') {
            return $this->reject(405, ['Allow' => 'GET'], 'Method Not Allowed');
        }

        if (\version_compare($request->getProtocolVersion(), '1.1', '<')) {
            return $this->reject(400, [], 'Bad Request');
        }

        if (
            !Handshake::hasToken($request->getHeader('Upgrade'), 'websocket')
            || !Handshake::hasToken($request->getHeader('Connection'), 'upgrade')
        ) {
            return $this->reject(400, [], 'Bad Request');
        }

        if (\trim($request->getHeaderLine('Sec-WebSocket-Version')) !== '13') {
            return $this->reject(
                426,
                [
                    'Sec-WebSocket-Version' => '13',
                    'Upgrade' => 'websocket',
                ],
                'Upgrade Required',
            );
        }

        $key = \trim($request->getHeaderLine('Sec-WebSocket-Key'));

        if (!Handshake::isValidKey($key)) {
            return $this->reject(400, [], 'Bad Request');
        }

        if (!$this->isOriginAllowed($request)) {
            return $this->reject(403, [], 'Forbidden');
        }

        foreach ($this->handshakeHandlers as $handler) {
            $rejection = $handler($request);

            if ($rejection !== null) {
                if (!$rejection->hasHeader('Connection')) {
                    $rejection = $rejection->withHeader('Connection', 'close');
                }

                return $rejection;
            }
        }

        $offered = Handshake::protocols($request->getHeader('Sec-WebSocket-Protocol'));
        $selected = Handshake::selectProtocol($offered, $this->options->subprotocols);

        $headers = [
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Accept' => Handshake::acceptKey($key),
        ];

        if ($selected !== null) {
            $headers['Sec-WebSocket-Protocol'] = $selected;
        }

        $bufferedData = $context->getBufferedData();
        $context->afterUpgrade(function (Connection $connection) use ($request, $selected, $bufferedData): void {
            $this->serveConnection($request, $connection, $bufferedData, $selected);
        });

        return new Response(101, $headers);
    }

    private function serveConnection(
        ServerRequestInterface $request,
        Connection $connection,
        string $bufferedData,
        ?string $selected,
    ): void {
        $websocket = new WebSocketConnection(
            new ServerTransport($connection),
            false,
            $this->options,
            $bufferedData,
            $request,
            $selected,
        );

        try {
            foreach ($this->handlers as $handler) {
                if ($websocket->isClosed()) {
                    break;
                }

                $handler($websocket);
            }
        } catch (\Throwable $error) {
            if (!$websocket->isClosed()) {
                $websocket->close(CloseCode::InternalError->value);
            }

            throw $error;
        } finally {
            if (!$websocket->isClosed()) {
                $websocket->close(CloseCode::Normal->value);
            }
        }
    }

    private function isOriginAllowed(ServerRequestInterface $request): bool
    {
        $originValues = $request->getHeader('Origin');

        if ($originValues === []) {
            return true;
        }

        if (\count($originValues) !== 1) {
            return false;
        }

        $origin = Handshake::normalizeOrigin($originValues[0]);

        if ($origin === null) {
            return false;
        }

        if ($this->options->allowedOrigins !== null) {
            return \in_array($origin, $this->options->allowedOrigins, true);
        }

        $scheme = \strtolower($request->getUri()->getScheme());

        return Handshake::originMatchesHost(
            $origin,
            $request->getHeaderLine('Host'),
            $scheme === '' ? null : $scheme,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function reject(int $status, array $headers, string $body): ResponseInterface
    {
        $headers['Content-Type'] = 'text/plain';
        $headers['Connection'] = 'close';

        return $this->createResponse($status, $headers, $body);
    }

    /**
     * @param array<string, string> $headers
     */
    private function createResponse(int $status, array $headers, string $body): ResponseInterface
    {
        return new Response($status, $headers, $body);
    }
}
