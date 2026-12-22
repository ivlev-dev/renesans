<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

use Psr\Http\Message\ServerRequestInterface;

interface ApiVersionResolverInterface
{
    public function resolve(ServerRequestInterface $request): ApiVersionResolution;
}
