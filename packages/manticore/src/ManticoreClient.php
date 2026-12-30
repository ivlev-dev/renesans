<?php

declare(strict_types=1);

namespace Renesans\Manticore;

use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Renesans\Manticore\Exception\ConnectionException;
use Renesans\Manticore\Exception\ManticoreException;
use Renesans\Manticore\Internal\SqlBuilder;

final class ManticoreClient
{
    private readonly string $baseUrl;

    private readonly HttpClient $http;

    private readonly bool $ownsHttp;

    private const ACCEPT_JSON = ['Accept' => 'application/json'];

    /** @var array<string, string> */
    private readonly array $jsonHeaders;

    public function __construct(
        string $baseUrl = 'https://manticore:9308',
        ?HttpClient $http = null,
        ?HttpClientOptions $options = null,
        bool $allowInsecureHttp = false,
    ) {
        $normalized = rtrim(trim($baseUrl), '/');
        $parts = parse_url($normalized);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';

        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            throw new \InvalidArgumentException('Invalid Manticore base URL: ' . $baseUrl);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('Manticore base URL must not contain credentials');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('Manticore base URL must not contain a query string or fragment');
        }

        if ($scheme === 'http' && !$allowInsecureHttp) {
            throw new \InvalidArgumentException(
                'Manticore base URL must use HTTPS; set allowInsecureHttp=true explicitly for localhost/development',
            );
        }

        $this->baseUrl = $normalized;
        $this->http = $http ?? new HttpClient($options ?? new HttpClientOptions());
        $this->ownsHttp = $http === null;
        $this->jsonHeaders = self::ACCEPT_JSON + ['Content-Type' => 'application/json'];
    }

    public function close(): void
    {
        if ($this->ownsHttp) {
            $this->http->close();
        }
    }

    /**
     * @return array<mixed>
     */
    public function sql(string $query): array
    {
        return $this->request('POST', '/sql?mode=raw', $query, 'text/plain; charset=utf-8');
    }

    /**
     * @return array<mixed>
     */
    public function query(string $sql): array
    {
        return $this->sql($sql);
    }

    /**
     * @param array<int|string, string> $columns
     * @param array<int|string, string|int|float|bool> $options
     */
    public function createTable(string $table, array $columns, array $options = []): void
    {
        $this->sql(SqlBuilder::createTable($table, $columns, $options));
    }

    public function dropTable(string $table): void
    {
        $this->sql(SqlBuilder::dropTable($table));
    }

    public function tableExists(string $table): bool
    {
        SqlBuilder::assertIdentifier($table, 'table');

        $result = $this->sql('SHOW TABLES');
        $first = $result[0] ?? null;

        if (!is_array($first)) {
            return false;
        }

        $data = $first['data'] ?? null;

        if (!is_array($data)) {
            return false;
        }

        foreach ($data as $row) {
            if (!is_array($row)) {
                continue;
            }

            $name = $row['Table'] ?? null;

            if (is_string($name) && strcasecmp($name, $table) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $document
     */
    public function insert(string $table, array $document): int|string
    {
        SqlBuilder::assertIdentifier($table, 'table');
        [$doc, $id] = $this->extractId($document);
        $payload = ['index' => $table, 'doc' => $doc];

        if ($id !== null) {
            $payload['id'] = $id;
        }

        $result = $this->request('POST', '/json/insert', $this->encodePayload($payload));

        return self::extractResultId($result, $id);
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return array<mixed>
     */
    public function insertMany(string $table, array $documents): array
    {
        SqlBuilder::assertIdentifier($table, 'table');

        if ($documents === []) {
            return [];
        }

        $lines = [];

        foreach ($documents as $document) {
            [$doc, $id] = $this->extractId($document);
            $action = ['index' => $table, 'doc' => $doc];

            if ($id !== null) {
                $action['id'] = $id;
            }

            $lines[] = $this->encodePayload(['insert' => $action]);
        }

        return $this->request('POST', '/bulk', implode("\n", $lines), 'application/x-ndjson');
    }

    /**
     * @param array<string, mixed> $document
     */
    public function replace(string $table, array $document): int|string
    {
        SqlBuilder::assertIdentifier($table, 'table');
        [$doc, $id] = $this->extractId($document, true);
        $payload = ['index' => $table, 'id' => $id, 'doc' => $doc];
        $result = $this->request('POST', '/json/replace', $this->encodePayload($payload));

        return self::extractResultId($result, $id);
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return array<mixed>
     */
    public function replaceMany(string $table, array $documents): array
    {
        SqlBuilder::assertIdentifier($table, 'table');

        if ($documents === []) {
            return [];
        }

        $lines = [];

        foreach ($documents as $document) {
            [$doc, $id] = $this->extractId($document, true);
            $lines[] = $this->encodePayload([
                'replace' => ['index' => $table, 'id' => $id, 'doc' => $doc],
            ]);
        }

        return $this->request('POST', '/bulk', implode("\n", $lines), 'application/x-ndjson');
    }

    /**
     * @param array<string, mixed> $document
     */
    public function update(string $table, int $id, array $document): void
    {
        SqlBuilder::assertIdentifier($table, 'table');

        if ($id <= 0) {
            throw new ManticoreException('Invalid document id');
        }

        unset($document['id']);

        if ($document === []) {
            throw new ManticoreException('Update document must not be empty');
        }

        $this->request('POST', '/json/update', $this->encodePayload([
            'index' => $table,
            'id' => $id,
            'doc' => $document,
        ]));
    }

    /**
     * @param int|list<int> $ids
     */
    public function delete(string $table, int|array $ids): void
    {
        SqlBuilder::assertIdentifier($table, 'table');

        if (is_int($ids)) {
            $ids = [$ids];
        }

        if ($ids === []) {
            return;
        }

        $normalized = [];

        foreach ($ids as $id) {
            if ($id <= 0) {
                throw new ManticoreException('Invalid document id');
            }

            $normalized[] = $id;
        }

        if (count($normalized) === 1) {
            $this->request('POST', '/json/delete', $this->encodePayload([
                'index' => $table,
                'id' => $normalized[0],
            ]));

            return;
        }

        $lines = [];

        foreach ($normalized as $id) {
            $lines[] = $this->encodePayload([
                'delete' => ['index' => $table, 'id' => $id],
            ]);
        }

        $this->request('POST', '/bulk', implode("\n", $lines), 'application/x-ndjson');
    }

    /**
     * @param array<string, mixed> $query
     * @return array<mixed>
     */
    public function search(string $table, array $query): array
    {
        SqlBuilder::assertIdentifier($table, 'table');

        $payload = $query;
        $payload['index'] = $table;

        if (!array_key_exists('query', $payload)) {
            if (array_key_exists('match', $payload)) {
                $match = $payload['match'];
                unset($payload['match']);
                $payload['query'] = ['match' => $match];
            } elseif (array_key_exists('match_all', $payload)) {
                $matchAll = $payload['match_all'];
                unset($payload['match_all']);
                $payload['query'] = ['match_all' => $matchAll];
            }
        }

        if (array_key_exists('filter', $payload)) {
            $filter = $payload['filter'];
            unset($payload['filter']);

            if (!is_array($filter)) {
                throw new ManticoreException('Search filter must be an array');
            }

            if ($filter !== []) {
                $filters = array_is_list($filter) ? $filter : [$filter];
                $payload['query'] = self::mergeFilter($payload['query'] ?? null, $filters);
            }
        }

        return $this->request('POST', '/json/search', $this->encodePayload($payload));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<mixed>
     */
    public function rawSearch(array $payload): array
    {
        return $this->request('POST', '/json/search', $this->encodePayload($payload));
    }

    /**
     * @return array<mixed>
     */
    private function request(
        string $method,
        string $path,
        ?string $body = null,
        string $contentType = 'application/json',
    ): array {
        if ($body === null) {
            $headers = self::ACCEPT_JSON;
        } elseif ($contentType === 'application/json') {
            $headers = $this->jsonHeaders;
        } else {
            $headers = self::ACCEPT_JSON + ['Content-Type' => $contentType];
        }

        $request = new Request($method, $this->baseUrl . $path, $headers, $body);

        try {
            $response = $this->http->sendRequest($request);
        } catch (HttpClientException $exception) {
            throw new ConnectionException(
                'Manticore connection failed: ' . $exception->getMessage(),
                0,
                '',
                null,
                $exception,
            );
        }

        $status = $response->getStatusCode();
        $rawBody = (string) $response->getBody();
        $decoded = null;
        $jsonError = null;

        if ($rawBody !== '') {
            try {
                $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                $jsonError = $exception;
            }
        }

        if ($status < 200 || $status >= 300) {
            $serverError = is_array($decoded) ? self::errorFromValue($decoded['error'] ?? null) : null;

            if ($serverError === null && trim($rawBody) !== '') {
                $serverError = trim($rawBody);
            }

            $message = 'Manticore request failed with HTTP ' . $status;

            if ($serverError !== null && $serverError !== '') {
                $message .= ': ' . $serverError;
            }

            throw new ManticoreException($message, $status, $rawBody, $serverError);
        }

        if ($jsonError !== null) {
            throw new ManticoreException(
                'Invalid JSON response from Manticore: ' . $rawBody,
                $status,
                $rawBody,
                null,
                $jsonError,
            );
        }

        if (!is_array($decoded)) {
            throw new ManticoreException('Unexpected Manticore response', $status, $rawBody);
        }

        $serverError = self::detectError($decoded);

        if ($serverError !== null) {
            throw new ManticoreException(
                'Manticore error: ' . $serverError,
                $status,
                $rawBody,
                $serverError,
            );
        }

        return $decoded;
    }

    /**
     * @param array<mixed> $decoded
     */
    private static function detectError(array $decoded): ?string
    {
        if (array_key_exists('error', $decoded)) {
            $error = self::errorFromValue($decoded['error']);

            if ($error !== null) {
                return $error;
            }
        }

        if (($decoded['errors'] ?? false) === true) {
            return 'Bulk request failed';
        }

        if (array_is_list($decoded)) {
            foreach ($decoded as $item) {
                if (!is_array($item) || !array_key_exists('error', $item)) {
                    continue;
                }

                $error = self::errorFromValue($item['error']);

                if ($error !== null) {
                    return $error;
                }
            }
        }

        return null;
    }

    private static function errorFromValue(mixed $value): ?string
    {
        if ($value === null || $value === false || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? null : $trimmed;
        }

        if (is_array($value)) {
            if ($value === []) {
                return null;
            }

            $reason = $value['reason'] ?? null;
            $type = $value['type'] ?? null;

            if (is_string($reason) && $reason !== '') {
                return is_string($type) && $type !== '' ? $type . ': ' . $reason : $reason;
            }

            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded === false ? 'Unknown Manticore error' : $encoded;
        }

        if (is_scalar($value)) {
            $trimmed = trim((string) $value);

            return $trimmed === '' ? null : $trimmed;
        }

        return 'Unknown Manticore error';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encodePayload(array $payload): string
    {
        try {
            return json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (\JsonException $exception) {
            throw new ManticoreException(
                'Unable to encode Manticore request: ' . $exception->getMessage(),
                0,
                '',
                null,
                $exception,
            );
        }
    }

    /**
     * @param array<string, mixed> $document
     * @return array{0: array<string, mixed>, 1: int|null}
     */
    private function extractId(array $document, bool $required = false): array
    {
        $id = null;

        if (array_key_exists('id', $document)) {
            $id = self::normalizeId($document['id']);
            unset($document['id']);
        }

        if ($required && $id === null) {
            throw new ManticoreException('Document id is required');
        }

        return [$document, $id];
    }

    private static function normalizeId(mixed $id): int
    {
        if (is_int($id) && $id > 0) {
            return $id;
        }

        if (is_string($id) && $id !== '' && ctype_digit($id) && strlen($id) <= 19 && $id[0] !== '0') {
            $intId = (int) $id;

            if ($intId > 0 && (string) $intId === $id) {
                return $intId;
            }
        }

        throw new ManticoreException('Invalid document id');
    }

    /**
     * @param array<mixed> $result
     */
    private static function extractResultId(array $result, ?int $fallback = null): int|string
    {
        $id = $result['id'] ?? $fallback;

        if (is_int($id)) {
            return $id;
        }

        if (is_string($id) && $id !== '') {
            return $id;
        }

        if (is_float($id)) {
            return sprintf('%.0f', $id);
        }

        throw new ManticoreException('Manticore response does not contain document id');
    }

    /**
     * @param array<mixed> $filters
     * @return array<string, mixed>
     */
    private static function mergeFilter(mixed $query, array $filters): array
    {
        if ($query === null || $query === [] || $query === ['match_all' => []]) {
            return ['bool' => ['filter' => array_values($filters)]];
        }

        if (
            is_array($query)
            && count($query) === 1
            && array_key_exists('bool', $query)
            && is_array($query['bool'])
        ) {
            $bool = $query['bool'];
            $existing = $bool['filter'] ?? [];

            if (!is_array($existing)) {
                $existing = [$existing];
            } elseif (!array_is_list($existing)) {
                $existing = [$existing];
            }

            $bool['filter'] = array_merge($existing, array_values($filters));

            return ['bool' => $bool];
        }

        if (!is_array($query)) {
            throw new ManticoreException('Search query must be an array');
        }

        return ['bool' => ['must' => [$query], 'filter' => array_values($filters)]];
    }
}
