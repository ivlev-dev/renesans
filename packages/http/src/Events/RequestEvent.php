<?php

declare(strict_types=1);

namespace Renesans\Http\Events;

use Psr\EventDispatcher\StoppableEventInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class RequestEvent implements StoppableEventInterface
{
    private bool $propagationStopped = false;

    public function __construct(
        private readonly ServerRequestInterface $request,
    ) {
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function getRequestId(): ?string
    {
        $requestId = $this->request->getAttribute('request_id');

        if (\is_string($requestId) && \trim($requestId) !== '') {
            return $requestId;
        }

        $header = \trim($this->request->getHeaderLine('X-Request-Id'));

        return $header === '' ? null : $header;
    }

    public function getRoute(): string
    {
        $route = $this->request->getAttribute('_route');

        if (\is_string($route) && \trim($route) !== '') {
            return $route;
        }

        $path = $this->request->getUri()->getPath();

        return $path === '' ? '/' : $path;
    }

    public function isPropagationStopped(): bool
    {
        return $this->propagationStopped;
    }

    public function stopPropagation(): void
    {
        $this->propagationStopped = true;
    }
}
