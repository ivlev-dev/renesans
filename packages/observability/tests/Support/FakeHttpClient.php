<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Support;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Throwable;

final class FakeHttpClient implements ClientInterface
{
    /**
     * @var list<RequestInterface>
     */
    public array $requests = [];

    /**
     * @var list<ResponseInterface|Throwable>
     */
    private array $responses = [];

    public function queueResponse(ResponseInterface|Throwable $response): self
    {
        $this->responses[] = $response;

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->responses);

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next ?? new Response(200, ['Content-Type' => 'application/json'], '{}');
    }
}
