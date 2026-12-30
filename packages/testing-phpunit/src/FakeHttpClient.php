<?php

declare(strict_types=1);

namespace Renesans\Testing\PhpUnit;

use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Request;
use Renesans\Testing\FakeHttpClientException;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;
use Renesans\Webhooks\SafeWebhookHttpClientInterface;
use Throwable;

final class FakeHttpClient implements ClientInterface, SafeWebhookHttpClientInterface
{
    /**
     * @var list<array{method: string, url: string|callable, response: ResponseInterface|callable|string}>
     */
    private array $routes = [];

    /**
     * @var \SplQueue<ResponseInterface|callable|string>
     */
    private \SplQueue $queue;

    /**
     * @var list<RequestInterface>
     */
    private array $requests = [];

    public function __construct()
    {
        $this->queue = new \SplQueue();
    }

    /**
     * @param string|callable(RequestInterface): bool $url
     * @param ResponseInterface|callable(RequestInterface): mixed|string $response
     */
    public function on(string $method, string|callable $url, ResponseInterface|callable|string $response): self
    {
        $normalizedMethod = strtoupper(trim($method));

        if ($normalizedMethod === '') {
            throw new InvalidArgumentException('Fake HTTP route method must not be empty');
        }

        $this->routes[] = [
            'method' => $normalizedMethod,
            'url' => $url,
            'response' => $response,
        ];

        return $this;
    }

    /**
     * @param ResponseInterface|callable(RequestInterface): mixed|string $response
     */
    public function queue(ResponseInterface|callable|string $response): self
    {
        $this->queue->enqueue($response);

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $method = $request->getMethod();
        $uri = $request->getUri();
        $headers = $request->getHeaders();
        $protocol = $request->getProtocolVersion();
        $body = self::captureBody($request);
        $recorded = new Request($method, $uri, $headers, new Stream($body), $protocol);
        $this->requests[] = $recorded;
        $dispatchFactory = static fn (): Request => new Request($method, $uri, $headers, new Stream($body), $protocol);
        $dispatch = null;

        if (!$this->queue->isEmpty()) {
            $response = $this->queue->dequeue();

            return $this->resolveResponse($response, $dispatchFactory, $dispatch);
        }

        $dispatchMethod = strtoupper($method);

        foreach ($this->routes as $route) {
            $routeMethod = $route['method'];

            if ($routeMethod !== '*' && $routeMethod !== 'ANY' && $routeMethod !== $dispatchMethod) {
                continue;
            }

            $url = $route['url'];

            if (is_callable($url)) {
                $dispatch ??= $dispatchFactory();
                $matches = $url($dispatch);
            } else {
                $matches = self::urlMatchesString($url, $recorded);
            }

            if (!$matches) {
                continue;
            }

            return $this->resolveResponse($route['response'], $dispatchFactory, $dispatch);
        }

        throw new FakeHttpClientException(sprintf(
            'No fake HTTP response registered for %s %s',
            ($dispatch ?? $recorded)->getMethod(),
            (string) ($dispatch ?? $recorded)->getUri(),
        ));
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

    public function clearRequests(): self
    {
        $this->requests = [];

        return $this;
    }

    public function clearQueue(): self
    {
        $this->queue = new \SplQueue();

        return $this;
    }

    public function clear(): self
    {
        $this->requests = [];
        $this->queue = new \SplQueue();

        return $this;
    }

    public function reset(): self
    {
        $this->requests = [];
        $this->queue = new \SplQueue();
        $this->routes = [];

        return $this;
    }

    /**
     * @param callable(RequestInterface): bool $callback
     */
    public function assertSent(callable $callback): void
    {
        $matched = false;

        foreach ($this->requests as $request) {
            if ($callback(self::copyRequest($request))) {
                $matched = true;
                break;
            }
        }

        Assert::assertTrue($matched, 'Expected a matching fake HTTP request to have been sent. ' . $this->describeRequests());
    }

    /**
     * @param string|callable(RequestInterface): bool $url
     */
    public function assertRequest(string $method, string|callable $url): void
    {
        $matched = false;

        foreach ($this->requests as $request) {
            if (!self::methodMatches($method, $request->getMethod())) {
                continue;
            }

            if (!self::urlMatches($url, self::copyRequest($request))) {
                continue;
            }

            $matched = true;
            break;
        }

        Assert::assertTrue($matched, sprintf(
            'Expected fake HTTP request %s %s to have been sent. %s',
            $method,
            is_string($url) ? $url : '[callable]',
            $this->describeRequests(),
        ));
    }

    /**
     * @param string|callable(RequestInterface): bool $url
     */
    public function assertNotSent(string $method, string|callable $url): void
    {
        $found = false;

        foreach ($this->requests as $request) {
            if (!self::methodMatches($method, $request->getMethod())) {
                continue;
            }

            if (!self::urlMatches($url, self::copyRequest($request))) {
                continue;
            }

            $found = true;
            break;
        }

        Assert::assertFalse($found, sprintf(
            'Unexpected fake HTTP request %s %s was sent. %s',
            $method,
            is_string($url) ? $url : '[callable]',
            $this->describeRequests(),
        ));
    }

    public function assertNothingSent(): void
    {
        Assert::assertCount(0, $this->requests, 'Expected no fake HTTP requests to have been sent. ' . $this->describeRequests());
    }

    public function assertSentCount(int $expected): void
    {
        Assert::assertCount($expected, $this->requests, $this->describeRequests());
    }

    /**
     * @param \Closure(): Request $dispatchFactory
     */
    private function resolveResponse(
        mixed $response,
        \Closure $dispatchFactory,
        ?RequestInterface $dispatch,
    ): ResponseInterface {
        if ($response instanceof ResponseInterface) {
            return self::snapshotResponse($response);
        }

        if (is_string($response)) {
            return new Response(200, [], $response);
        }

        if (!is_callable($response)) {
            throw new FakeHttpClientException('Fake HTTP response must be a ResponseInterface, string or callable');
        }

        $request = $dispatch ?? $dispatchFactory();

        try {
            $result = $response($request);
        } catch (FakeHttpClientException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new FakeHttpClientException('Fake HTTP response callback failed: ' . $error->getMessage(), 0, $error);
        }

        if ($result instanceof ResponseInterface) {
            return self::snapshotResponse($result);
        }

        if (is_string($result)) {
            return new Response(200, [], $result);
        }

        if (is_array($result)) {
            $status = $result['status'] ?? 200;

            if (!is_int($status)) {
                throw new FakeHttpClientException('Fake HTTP response array "status" must be an integer');
            }

            $headers = $result['headers'] ?? [];

            if (!is_array($headers)) {
                throw new FakeHttpClientException('Fake HTTP response array "headers" must be an array');
            }

            $normalizedHeaders = [];

            foreach ($headers as $name => $value) {
                if (!is_string($name)) {
                    throw new FakeHttpClientException('Fake HTTP response header names must be strings');
                }

                if (is_string($value)) {
                    $normalizedHeaders[$name] = $value;

                    continue;
                }

                if (!is_array($value)) {
                    throw new FakeHttpClientException('Fake HTTP response header values must be strings or lists of strings');
                }

                $list = [];

                foreach ($value as $item) {
                    if (!is_string($item)) {
                        throw new FakeHttpClientException('Fake HTTP response header values must be strings or lists of strings');
                    }

                    $list[] = $item;
                }

                $normalizedHeaders[$name] = $list;
            }

            $body = $result['body'] ?? '';

            if (!is_string($body)) {
                throw new FakeHttpClientException('Fake HTTP response array "body" must be a string');
            }

            return new Response($status, $normalizedHeaders, $body);
        }

        throw new FakeHttpClientException(
            'Fake HTTP response callback must return a ResponseInterface, string or array{status?: int, headers?: array<string, string|list<string>>, body?: string}',
        );
    }

    /**
     * @param string|callable(RequestInterface): bool $url
     */
    private static function urlMatches(string|callable $url, RequestInterface $request): bool
    {
        if (is_callable($url)) {
            return (bool) $url($request);
        }

        return self::urlMatchesString($url, $request);
    }

    private static function urlMatchesString(string $url, RequestInterface $request): bool
    {
        $uri = $request->getUri();
        $target = (string) $uri;

        if ($url === $target) {
            return true;
        }

        if (!str_contains($url, '*')) {
            if (str_contains($url, '?')) {
                return false;
            }

            if ($uri->getQuery() === '') {
                return false;
            }

            return $url === (string) $uri->withQuery('');
        }

        $withoutQuery = (string) $uri->withQuery('');

        return fnmatch($url, $target) || fnmatch($url, $withoutQuery);
    }

    private static function methodMatches(string $expected, string $actual): bool
    {
        $normalized = strtoupper(trim($expected));

        if ($normalized === '*' || $normalized === 'ANY') {
            return true;
        }

        return $normalized === strtoupper($actual);
    }

    private static function copyRequest(RequestInterface $request): Request
    {
        $body = self::captureBody($request);

        return new Request(
            $request->getMethod(),
            $request->getUri(),
            $request->getHeaders(),
            new Stream($body),
            $request->getProtocolVersion(),
        );
    }

    private static function snapshotResponse(ResponseInterface $response): ResponseInterface
    {
        $body = self::captureBody($response);
        $headers = [];

        foreach ($response->getHeaders() as $name => $values) {
            $list = [];

            foreach ($values as $value) {
                $list[] = (string) $value;
            }

            $headers[$name] = $list;
        }

        return new Response(
            $response->getStatusCode(),
            $headers,
            new Stream($body),
            $response->getProtocolVersion(),
            $response->getReasonPhrase(),
        );
    }

    private static function captureBody(RequestInterface|ResponseInterface $message): string
    {
        $stream = $message->getBody();

        if (!$stream->isSeekable()) {
            return $stream->getContents();
        }

        if ($stream->getSize() === 0) {
            return '';
        }

        try {
            $position = $stream->tell();
        } catch (Throwable) {
            $position = null;
        }

        try {
            $stream->rewind();

            return $stream->getContents();
        } finally {
            try {
                if ($position !== null) {
                    $stream->seek($position);
                } else {
                    $stream->rewind();
                }
            } catch (Throwable) {
                // Best-effort stream rewind/seek for readable test body.
            }
        }
    }

    private function describeRequests(): string
    {
        if ($this->requests === []) {
            return 'No requests were sent.';
        }

        $parts = [];

        foreach ($this->requests as $request) {
            $parts[] = $request->getMethod() . ' ' . (string) $request->getUri();
        }

        return sprintf('Sent %d request(s): %s', count($this->requests), implode('; ', $parts));
    }
}
