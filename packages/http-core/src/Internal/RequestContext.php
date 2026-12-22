<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Tracks the most specific request seen inside the pipeline so the error
 * boundary can hand middleware-added attributes (route, request_id, auth
 * context, tracing span) to the error handler.
 *
 * @internal
 */
final class RequestContext
{
    public function __construct(
        private ServerRequestInterface $request,
    ) {
    }

    public function update(ServerRequestInterface $request): void
    {
        $this->request = $request;
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }
}
