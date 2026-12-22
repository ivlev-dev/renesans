<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Support;

use Closure;
use LogicException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Oidc\Client\AddressFilteringHttpClientInterface;
use Renesans\Oidc\Client\NonRedirectingHttpClientInterface;

final class FakeHttpClient implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface
{
    /** @var list<ResponseInterface> */
    private array $queue = [];

    /** @var list<RequestInterface> */
    private array $requests = [];

    /** @var (Closure(RequestInterface): ResponseInterface)|null */
    private ?Closure $handler = null;

    public function enqueue(ResponseInterface ...$responses): void
    {
        foreach ($responses as $response) {
            $this->queue[] = $response;
        }
    }

    /**
     * @param Closure(RequestInterface): ResponseInterface $handler
     */
    public function route(Closure $handler): void
    {
        $this->handler = $handler;
    }

    public function withAddressFilter(Closure $addressFilter): ClientInterface
    {
        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        if ($this->handler !== null) {
            return ($this->handler)($request);
        }

        if ($this->queue === []) {
            throw new LogicException('FakeHttpClient response queue is empty');
        }

        return array_shift($this->queue);
    }

    /**
     * @return list<RequestInterface>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    public function lastRequest(): RequestInterface
    {
        if ($this->requests === []) {
            throw new LogicException('No requests have been sent');
        }

        return $this->requests[count($this->requests) - 1];
    }

    public function requestCount(): int
    {
        return count($this->requests);
    }

    /**
     * @return array<string, string>
     */
    public static function formParams(RequestInterface $request): array
    {
        $body = (string) $request->getBody();
        $params = [];
        parse_str($body, $params);

        $result = [];

        foreach ($params as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    public static function queryParams(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);

        if (!is_string($query)) {
            return [];
        }

        $params = [];
        parse_str($query, $params);
        $result = [];

        foreach ($params as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
