<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests\Support;

use Closure;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class FakeHttpClient implements ClientInterface
{
    /**
     * @var list<RequestInterface>
     */
    public array $requests = [];

    /**
     * @var Closure(RequestInterface): ResponseInterface
     */
    private readonly Closure $handler;

    /**
     * @param callable(RequestInterface): ResponseInterface $handler
     */
    public function __construct(callable $handler)
    {
        $this->handler = Closure::fromCallable($handler);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return ($this->handler)($request);
    }

    /**
     * @return list<RequestInterface>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    public function clearRequests(): void
    {
        $this->requests = [];
    }

    public function lastRequest(): RequestInterface
    {
        $request = end($this->requests);
        if (!$request instanceof RequestInterface) {
            throw new \RuntimeException('No requests recorded');
        }

        return $request;
    }
}
