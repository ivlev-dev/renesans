<?php

declare(strict_types=1);

namespace Renesans\Observability\Security;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class EndpointAccessMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly EndpointAccessPolicy $policy)
    {
    }

    public function getPolicy(): EndpointAccessPolicy
    {
        return $this->policy;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $denied = $this->policy->enforce($request);

        if ($denied !== null) {
            return $denied;
        }

        return $handler->handle($request);
    }
}
