<?php

declare(strict_types=1);

namespace Renesans\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Middleware-aware HTTP upgrade handler (for example WebSocket handshake).
 *
 * The handler is invoked inside the server's PSR-15 middleware pipeline, so
 * global middleware (auth, rate limit, CSRF, security headers, tracing, ...)
 * can inspect, modify or reject the upgrade request before the 101 response
 * is sent. Return a response to finish the handshake decision:
 *
 *  - `101 Switching Protocols` accepts the upgrade. Middleware post-processing
 *    is applied first, then the server sends the response and runs callbacks
 *    registered with {@see UpgradeContext::afterUpgrade()}.
 *  - any other status rejects the upgrade. The response is sent and the
 *    connection is closed.
 */
interface UpgradeHandlerInterface
{
    public function handleUpgrade(ServerRequestInterface $request, UpgradeContext $context): ResponseInterface;
}
