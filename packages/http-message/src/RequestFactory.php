<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use InvalidArgumentException;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

final class RequestFactory implements RequestFactoryInterface
{
    /**
     * @param mixed $uri
     */
    public function createRequest(string $method, $uri): RequestInterface
    {
        if (!is_string($uri) && !$uri instanceof UriInterface) {
            throw new InvalidArgumentException('URI must be a string or a UriInterface instance');
        }

        return new Request($method, $uri);
    }
}
