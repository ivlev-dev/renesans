<?php

declare(strict_types=1);

namespace Renesans\Qdrant;

use JsonException;
use Psr\Http\Client\ClientInterface;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Renesans\Qdrant\Exception\ConnectionException;
use Renesans\Qdrant\Exception\QdrantException;

final class QdrantClient
{
    private readonly string $baseUrl;

    private readonly ClientInterface $http;

    private readonly bool $ownsHttp;

    /** @var array<string, string> */
    private readonly array $headers;

    /** @var array<string, string> */
    private readonly array $jsonHeaders;

    public function __construct(
        string $baseUrl = 'https://qdrant:6333',
        private readonly ?string $apiKey = null,
        ?ClientInterface $http = null,
        ?HttpClientOptions $options = null,
        bool $allowInsecureHttp = false,
    ) {
        $this->baseUrl = self::validateBaseUrl($baseUrl, $allowInsecureHttp);
        $this->ownsHttp = $http === null;
        $this->http = $http ?? new HttpClient(($options ?? new HttpClientOptions())->withRedirectsDisabled());
        $headers = [];

        if ($this->apiKey !== null && $this->apiKey !== '') {
            $headers['api-key'] = $this->apiKey;
        }

        $this->headers = $headers;
        $headers['Content-Type'] = 'application/json';
        $this->jsonHeaders = $headers;
    }

    private static function validateBaseUrl(string $baseUrl, bool $allowInsecureHttp): string
    {
        $normalized = rtrim(trim($baseUrl), '/');

        if ($normalized === '') {
            throw new \InvalidArgumentException('Qdrant base URL must not be empty');
        }

        $parts = parse_url($normalized);

        if (!is_array($parts)) {
            throw new \InvalidArgumentException('Invalid Qdrant base URL: ' . $baseUrl);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = $parts['host'] ?? null;

        if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || $host === '') {
            throw new \InvalidArgumentException('Qdrant base URL must use http or https with a host: ' . $baseUrl);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('Qdrant base URL must not contain credentials');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('Qdrant base URL must not contain a query string or fragment');
        }

        if ($scheme === 'http' && !$allowInsecureHttp) {
            throw new \InvalidArgumentException(
                'Qdrant base URL must use HTTPS; set allowInsecureHttp=true explicitly for localhost/development',
            );
        }

        return $normalized;
    }

    public function close(): void
    {
        if ($this->ownsHttp && $this->http instanceof HttpClient) {
            $this->http->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'baseUrl' => $this->baseUrl,
            'apiKey' => $this->apiKey === null || $this->apiKey === '' ? null : '[redacted]',
            'headers' => self::redactHeaders($this->headers),
            'jsonHeaders' => self::redactHeaders($this->jsonHeaders),
            'ownsHttp' => $this->ownsHttp,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listCollections(): array
    {
        $response = $this->request('GET', '/collections');
        $result = $this->result($response);
        $collections = $result['collections'] ?? null;

        if (!is_array($collections)) {
            throw new QdrantException('Unexpected Qdrant response: missing collections list');
        }

        return array_values($collections);
    }

    public function collectionExists(string $name): bool
    {
        try {
            $this->request('GET', '/collections/' . rawurlencode($name));

            return true;
        } catch (QdrantException $error) {
            if ($error->getStatusCode() === 404) {
                return false;
            }

            throw $error;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getCollection(string $name): array
    {
        return $this->result($this->request('GET', '/collections/' . rawurlencode($name)));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createCollection(
        string $name,
        int $vectorSize,
        string $distance = 'Cosine',
        array $options = [],
    ): bool {
        if ($vectorSize < 1) {
            throw new QdrantException('Vector size must be positive');
        }

        $vectors = $options['vectors'] ?? [
            'size' => $vectorSize,
            'distance' => $distance,
        ];

        $body = ['vectors' => $vectors];
        unset($options['vectors']);
        $body = array_merge($body, $options);

        $response = $this->request('PUT', '/collections/' . rawurlencode($name), $body);

        return ($response['result'] ?? null) === true;
    }

    public function deleteCollection(string $name): bool
    {
        $response = $this->request('DELETE', '/collections/' . rawurlencode($name));

        return ($response['result'] ?? null) === true;
    }

    /**
     * @param array<int|string, mixed> $points
     * @return array<string, mixed>
     */
    public function upsert(string $collection, array $points, bool $wait = true): array
    {
        $source = isset($points['points']) && is_array($points['points']) ? $points['points'] : $points;
        $prepared = [];

        foreach ($source as $point) {
            if (!is_array($point)) {
                throw new QdrantException('Each point must be an array');
            }

            if (array_key_exists('payload', $point) && $point['payload'] === null) {
                unset($point['payload']);
            }

            $prepared[] = $point;
        }

        $response = $this->request(
            'PUT',
            '/collections/' . rawurlencode($collection) . '/points?wait=' . ($wait ? 'true' : 'false'),
            ['points' => $prepared],
        );

        return $this->result($response);
    }

    /**
     * @param list<int|string> $ids
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function retrieve(string $collection, array $ids, array $options = []): array
    {
        $body = [
            'ids' => $ids,
            'with_payload' => $options['with_payload'] ?? true,
            'with_vector' => $options['with_vector'] ?? true,
        ];

        unset($options['with_payload'], $options['with_vector'], $options['ids']);
        $body = array_merge($body, $options);

        $response = $this->request(
            'POST',
            '/collections/' . rawurlencode($collection) . '/points',
            $body,
        );

        return $this->result($response);
    }

    /**
     * @param list<int|string> $ids
     * @return array<string, mixed>
     */
    public function deletePoints(string $collection, array $ids, bool $wait = true): array
    {
        $response = $this->request(
            'POST',
            '/collections/' . rawurlencode($collection) . '/points/delete?wait=' . ($wait ? 'true' : 'false'),
            ['points' => $ids],
        );

        return $this->result($response);
    }

    /**
     * @param list<float> $vector
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $options
     * @return list<array<string, mixed>>
     */
    public function search(
        string $collection,
        array $vector,
        int $limit = 10,
        array $filter = [],
        array $options = [],
    ): array {
        if ($limit < 1) {
            throw new QdrantException('Search limit must be positive');
        }

        $body = [
            'vector' => $vector,
            'limit' => $limit,
            'with_payload' => $options['with_payload'] ?? true,
            'with_vector' => $options['with_vector'] ?? false,
        ];

        if ($filter !== []) {
            $body['filter'] = $filter;
        }

        unset($options['with_payload'], $options['with_vector'], $options['vector'], $options['limit']);
        $body = array_merge($body, $options);

        $response = $this->request(
            'POST',
            '/collections/' . rawurlencode($collection) . '/points/search',
            $body,
        );

        $result = $this->result($response);

        return array_values($result);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function scroll(string $collection, array $options = []): array
    {
        $response = $this->request(
            'POST',
            '/collections/' . rawurlencode($collection) . '/points/scroll',
            $options,
        );

        return $this->result($response);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<int|string> $ids
     * @return array<string, mixed>
     */
    public function setPayload(string $collection, array $payload, array $ids, bool $wait = true): array
    {
        $response = $this->request(
            'POST',
            '/collections/' . rawurlencode($collection) . '/points/payload?wait=' . ($wait ? 'true' : 'false'),
            [
                'payload' => $payload,
                'points' => $ids,
            ],
        );

        return $this->result($response);
    }

    /**
     * @param list<string> $keys
     * @param list<int|string> $ids
     * @return array<string, mixed>
     */
    public function deletePayload(string $collection, array $keys, array $ids, bool $wait = true): array
    {
        $response = $this->request(
            'POST',
            '/collections/' . rawurlencode($collection) . '/points/payload/delete?wait=' . ($wait ? 'true' : 'false'),
            [
                'keys' => $keys,
                'points' => $ids,
            ],
        );

        return $this->result($response);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $url = $this->baseUrl . $path;
        $payload = null;

        if ($body !== null) {
            try {
                $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (JsonException $error) {
                throw new QdrantException('Failed to encode Qdrant request body: ' . $error->getMessage(), previous: $error);
            }
        }

        $request = new Request($method, $url, $body === null ? $this->headers : $this->jsonHeaders, $payload);

        try {
            $response = $this->http->sendRequest($request);
        } catch (NetworkException $error) {
            throw new ConnectionException('Qdrant connection failed: ' . $error->getMessage(), previous: $error);
        }

        $status = $response->getStatusCode();
        $rawBody = (string) $response->getBody();

        if ($status < 200 || $status >= 300) {
            $summary = self::summarizeBody($rawBody);
            $message = sprintf(
                'Qdrant request %s %s failed with status %d: %s',
                $method,
                $path,
                $status,
                $summary,
            );

            throw new QdrantException($message, $status, $summary);
        }

        if ($status === 204 || strspn($rawBody, " \t\r\n\0\x0B") === strlen($rawBody)) {
            return [];
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new QdrantException(
                'Failed to decode Qdrant response: ' . $error->getMessage(),
                $status,
                $rawBody,
                $error,
            );
        }

        if (!is_array($decoded)) {
            throw new QdrantException('Unexpected Qdrant response: expected JSON object or array', $status, $rawBody);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function result(array $response): array
    {
        $result = $response['result'] ?? null;

        if (!is_array($result)) {
            throw new QdrantException('Unexpected Qdrant response: missing result');
        }

        return $result;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function redactHeaders(array $headers): array
    {
        $redacted = [];

        foreach ($headers as $name => $value) {
            $redacted[$name] = preg_match('/api[-_]?key|token|auth|secret|password|cookie/i', $name) === 1
                ? '[redacted]'
                : $value;
        }

        return $redacted;
    }

    private static function summarizeBody(string $body): string
    {
        if (strlen($body) <= 512) {
            return $body;
        }

        return substr($body, 0, 509) . '...';
    }
}
