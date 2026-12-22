<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests\Support;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Webhooks\SafeWebhookHttpClientInterface;

final class FakeHttpClient implements ClientInterface, SafeWebhookHttpClientInterface
{
    /** @var list<ResponseInterface|\Throwable|callable(RequestInterface): ResponseInterface> */
    private array $queue = [];

    /** @var list<RequestInterface> */
    private array $requests = [];

    /**
     * @param ResponseInterface|\Throwable|callable(RequestInterface): ResponseInterface ...$responses
     */
    public function __construct(mixed ...$responses)
    {
        $this->queue = $responses;
    }

    public function queue(mixed $response): self
    {
        $this->queue[] = $response;

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        if ($this->queue === []) {
            throw new FakeHttpException('No fake HTTP response queued');
        }

        $response = array_shift($this->queue);

        if ($response instanceof \Throwable) {
            throw $response;
        }

        if (is_callable($response)) {
            return $response($request);
        }

        if (!$response instanceof ResponseInterface) {
            throw new FakeHttpException('Invalid fake HTTP response');
        }

        return $response;
    }

    /**
     * @return list<RequestInterface>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    public function lastRequest(): ?RequestInterface
    {
        $count = count($this->requests);

        return $count === 0 ? null : $this->requests[$count - 1];
    }

    public function requestCount(): int
    {
        return count($this->requests);
    }
}
