<?php

declare(strict_types=1);

namespace Renesans\Observability\Health;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Observability\Security\EndpointAccessPolicy;

final class LivenessHandler implements RequestHandlerInterface
{
    public function __construct(private readonly ?EndpointAccessPolicy $accessPolicy = null)
    {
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
                ['Allow' => 'GET, HEAD', 'Content-Type' => 'application/json'],
                '{"error":"method_not_allowed"}',
            );
        }

        return new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}');
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        return $this->handle($request);
    }
}
