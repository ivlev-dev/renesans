<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;

final class ServerRequestFactory implements ServerRequestFactoryInterface
{
    /**
     * @param mixed $uri
     * @param array<string, mixed> $serverParams
     */
    public function createServerRequest(string $method, $uri, array $serverParams = []): ServerRequestInterface
    {
        if (!is_string($uri) && !$uri instanceof UriInterface) {
            throw new InvalidArgumentException('URI must be a string or a UriInterface instance');
        }

        return new ServerRequest($method, $uri, [], null, '1.1', $serverParams);
    }
}
