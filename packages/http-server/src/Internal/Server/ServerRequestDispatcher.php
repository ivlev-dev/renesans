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
        return $this->dispatchInternal($request, null);
    }

    public function dispatchError(Throwable $error, ?ServerRequestInterface $request): ResponseInterface
    {
        if ($request === null) {
            $response = $this->pipeline->resolveError($error, new \Renesans\Http\Message\ServerRequest('GET', '/'));

            if ($response->hasHeader(InternalResponseHeaders::ERROR_RESPONSE)) {
                $response = $response->withoutHeader(InternalResponseHeaders::ERROR_RESPONSE);
            }

            return $response;
        }

        return $this->dispatchInternal($request, $error);
    }

    private function dispatchInternal(ServerRequestInterface $request, ?Throwable $error): ResponseInterface
    {
        $eventsEnabled = $this->events->isEnabled();
        $resolver = fn (Throwable $failure, ServerRequestInterface $current): ResponseInterface => $this->pipeline->resolveError($failure, $current);
        $context = new RequestContext($request, $resolver);

        if ($error === null && !$eventsEnabled && !$this->pipeline->hasMiddlewares()) {
            $request = $request->withAttribute(RequestContext::class, $context);

            try {
                $response = $this->pipeline->handleTerminal($request);
            } catch (Throwable $failure) {
                $this->errorTracker->record($context, $failure);
                $response = $this->pipeline->resolveError($failure, $context->getRequest());
            }

            if ($response->hasHeader(InternalResponseHeaders::ERROR_RESPONSE)) {
                $response = $response->withoutHeader(InternalResponseHeaders::ERROR_RESPONSE);
            }

            return $response;
        }

        $incoming = $request;
        $request = $request->withAttribute(RequestContext::class, $context);

        if ($eventsEnabled) {
            $this->events->publish(new RequestReceived($incoming));
        }

        if ($error !== null) {
            $this->errorTracker->record($context, $error);

            try {
                $response = $this->pipeline->handleError($error, $request);
            } catch (Throwable $failure) {
                $this->errorTracker->record($context, $failure);
                $response = $this->pipeline->resolveError($failure, $context->getRequest());
            }
        } else {
            try {
                $response = $this->pipeline->dispatcher()->handle($request);
            } catch (Throwable $failure) {
                $this->errorTracker->record($context, $failure);
                $response = $this->pipeline->resolveError($failure, $context->getRequest());
            }
        }

        if ($response->hasHeader(InternalResponseHeaders::ERROR_RESPONSE)) {
            $response = $response->withoutHeader(InternalResponseHeaders::ERROR_RESPONSE);
        }

        if (!$eventsEnabled) {
            return $response;
        }

        $eventRequest = $context->getRequest();

        if ($eventRequest->getAttribute(RequestContext::class) !== null) {
            $eventRequest = $eventRequest->withoutAttribute(RequestContext::class);
        }

        $recordedError = $this->errorTracker->take($context);

        if ($recordedError !== null) {
            $this->events->publish(new RequestFailed($eventRequest, $recordedError, $response));
        }

        $this->events->publish(new RequestHandled($eventRequest, $response));

        return $response;
    }
}
