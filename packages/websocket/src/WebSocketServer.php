<?php

declare(strict_types=1);

namespace Renesans\WebSocket;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\UpgradeContext;
use Renesans\WebSocket\Internal\Handshake;
use Renesans\WebSocket\Internal\ServerTransport;

final class WebSocketServer
{
    /** @var list<callable(WebSocketConnection): void> */
    private array $handlers = [];

    public function __construct(
        private readonly WebSocketOptions $options = new WebSocketOptions(),
    ) {
    }

    public function attach(HttpServer $http): self
    {
        $http->onUpgrade('websocket', $this->handleUpgrade(...));

        return $this;
    }

    public function onConnection(callable $handler): self
    {
        $this->handlers[] = $handler;

        return $this;
    }

    public function getOptions(): WebSocketOptions
    {
        return $this->options;
    }

    private function handleUpgrade(UpgradeContext $context): void
    {
        $request = $context->getRequest();

        if (\strtoupper($request->getMethod()) !== 'GET') {
            $this->reject($context, 405, ['Allow' => 'GET'], 'Method Not Allowed');

            return;
        }

        if (\version_compare($request->getProtocolVersion(), '1.1', '<')) {
            $this->reject($context, 400, [], 'Bad Request');

            return;
        }

        if (
            !Handshake::hasToken($request->getHeader('Upgrade'), 'websocket')
            || !Handshake::hasToken($request->getHeader('Connection'), 'upgrade')
        ) {
            $this->reject($context, 400, [], 'Bad Request');

            return;
        }

        if (\trim($request->getHeaderLine('Sec-WebSocket-Version')) !== '13') {
            $this->reject(
                $context,
                426,
                [
                    'Sec-WebSocket-Version' => '13',
                    'Upgrade' => 'websocket',
                ],
                'Upgrade Required',
            );

            return;
        }

        $key = \trim($request->getHeaderLine('Sec-WebSocket-Key'));

        if (!Handshake::isValidKey($key)) {
            $this->reject($context, 400, [], 'Bad Request');

            return;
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

        $context->accept(new Response(101, $headers));

        $connection = new WebSocketConnection(
            new ServerTransport($context->getConnection()),
            false,
            $this->options,
            $context->getBufferedData(),
            $request,
            $selected,
        );

        try {
            foreach ($this->handlers as $handler) {
                if ($connection->isClosed()) {
                    break;
                }

                $handler($connection);
            }
        } finally {
            if (!$connection->isClosed()) {
                $connection->close(CloseCode::Normal->value);
            }
        }
    }

    /**
     * @param array<string, string> $headers
     */
    private function reject(UpgradeContext $context, int $status, array $headers, string $body): void
    {
        $headers['Content-Type'] = 'text/plain';
        $headers['Connection'] = 'close';
        $context->accept($this->createResponse($status, $headers, $body));
    }

    /**
     * @param array<string, string> $headers
     */
    private function createResponse(int $status, array $headers, string $body): ResponseInterface
    {
        return new Response($status, $headers, $body);
    }
}
