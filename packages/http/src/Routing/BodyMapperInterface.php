<?php

declare(strict_types=1);

namespace Renesans\Http\Routing;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Maps a request body to a typed DTO. Renesans\Serializer\RequestMapper
 * matches this method signature and can be passed directly as a duck-typed mapper.
 */
interface BodyMapperInterface
{
    public function map(ServerRequestInterface $request, string $class): object;
}
