<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Observability\Security\EndpointAccessPolicy;

final class MetricsHandler implements RequestHandlerInterface
{
    public const CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    public function __construct(
        private readonly MetricsRegistry $registry,
        private readonly ?EndpointAccessPolicy $accessPolicy = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->accessPolicy?->enforce($request, false);

        if ($denied !== null) {
            return $denied;
        }

        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'HEAD') {
            return new Response(
                405,
                ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8'],
                "method not allowed\n",
            );
        }

        return new Response(
            200,
            ['Content-Type' => self::CONTENT_TYPE],
            $this->registry->render(),
        );
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        return $this->handle($request);
    }
}
