<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Observability\Security\EndpointAccessPolicy;

final class PrometheusHandler implements RequestHandlerInterface
{
    private readonly MetricsHandler $handler;

    public function __construct(MetricsRegistry $registry, ?EndpointAccessPolicy $accessPolicy = null)
    {
        $this->handler = new MetricsHandler($registry, $accessPolicy);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->handler->handle($request);
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        return $this->handle($request);
    }
}
