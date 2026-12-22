<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Events\RequestFailed;
use Renesans\Http\Events\RequestHandled;
use Renesans\Http\Events\RequestReceived;
use Renesans\Http\Internal\RequestContext;
use Throwable;

/**
 * Dispatches a request through the pipeline, tracks the request context and
 * publishes lifecycle events around it.
 *
 * @internal
 */
final class ServerRequestDispatcher
{
    public function __construct(
        private readonly RequestPipeline $pipeline,
        private readonly RequestLifecycleEvents $events,
        private readonly RequestErrorTracker $errorTracker,
    ) {
    }

    public function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $incoming = $request;
        $context = new RequestContext($request);
        $request = $request->withAttribute(RequestContext::class, $context);

        $this->events->publish(new RequestReceived($incoming));

        try {
            $response = $this->pipeline->dispatcher()->handle($request);
        } catch (Throwable $error) {
            $this->errorTracker->record($context, $error);
            $response = $this->pipeline->resolveError($error, $context->getRequest());
        }

        if ($response->hasHeader(InternalResponseHeaders::ERROR_RESPONSE)) {
            $response = $response->withoutHeader(InternalResponseHeaders::ERROR_RESPONSE);
        }

        $eventRequest = $context->getRequest();

        if ($eventRequest->getAttribute(RequestContext::class) !== null) {
            $eventRequest = $eventRequest->withoutAttribute(RequestContext::class);
        }

        $error = $this->errorTracker->take($context);

        if ($error !== null) {
            $this->events->publish(new RequestFailed($eventRequest, $error, $response));
        }

        $this->events->publish(new RequestHandled($eventRequest, $response));

        return $response;
    }
}
