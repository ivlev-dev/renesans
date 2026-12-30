<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\Stream;
use Renesans\Http\Router;
use Renesans\OpenApi\Internal\CompiledDocument;
use Renesans\OpenApi\Validation\JsonSchemaValidator;
use Renesans\OpenApi\Validation\RequestValidationResult;
use Renesans\OpenApi\Validation\ResponseValidationResult;
use Renesans\OpenApi\Validation\ValidationError;
use RuntimeException;
use Throwable;

/**
 * Validates incoming PSR-7 requests (and optionally responses) against an
 * OpenAPI 3.1 document.
 */
final class OpenApiRequestValidator
{
    /** @var array<string, mixed> */
    private readonly array $document;

    private readonly CompiledDocument $compiled;

    private readonly JsonSchemaValidator $schemaValidator;

    /**
     * @param Document|OpenApi|OpenApiGenerator|array<string, mixed>|string $source
     */
    public function __construct(
        Document|OpenApi|OpenApiGenerator|array|string $source,
        private readonly ?string $compiledCacheDirectory = null,
    ) {
        $this->document = self::loadDocument($source, $compiledCacheDirectory);
        $this->compiled = CompiledDocument::fromArray($this->document);
        $this->schemaValidator = new JsonSchemaValidator($this->document);
    }

    /**
     * @param array<string, mixed> $document
     */
    public static function fromArray(array $document, ?string $compiledCacheDirectory = null): self
    {
        return new self($document, $compiledCacheDirectory);
    }

    public static function fromJsonFile(string $path, ?string $compiledCacheDirectory = null): self
    {
        return new self($path, $compiledCacheDirectory);
    }

    public static function fromGenerator(OpenApiGenerator $generator): self
    {
        return new self($generator);
    }

    /**
     * @param callable(OpenApiRoute): mixed|null $handlerMetadataResolver
     */
    public static function fromRouter(
        Router $router,
        ?callable $handlerMetadataResolver = null,
        ?string $compiledCacheDirectory = null,
    ): self {
        $generator = OpenApiGenerator::fromRouter($router, $handlerMetadataResolver);

        return new self($generator, $compiledCacheDirectory);
    }

    /**
     * @return array<string, mixed>
     */
    public function document(): array
    {
        return $this->document;
    }

    public function validate(ServerRequestInterface $request): RequestValidationResult
    {
        $method = strtoupper($request->getMethod());
        $path = $request->getUri()->getPath();

        if ($path === '') {
            $path = '/';
        }

        $match = $this->compiled->find($method, $path);

        if ($match === null) {
            return new RequestValidationResult(false, null, null, null, [], $request);
        }

        $operation = $match['operation'];
        $pathItem = $match['pathItem'];
        $errors = [];
        $pathParams = $match['pathParams'];
        $queryData = $this->parseQuery($request);
        $query = $queryData['values'];
        $duplicateQuery = $queryData['duplicates'];
        $cookies = $this->parseCookies($request);

        foreach ($this->collectParameters($pathItem, $operation) as $parameter) {
            $this->validateParameter(
                $parameter,
                $request,
                $pathParams,
                $query,
                $duplicateQuery,
                $cookies,
                $errors,
            );
        }

        $currentRequest = $request;

        if ($method !== 'HEAD') {
            $currentRequest = $this->validateBody($operation, $request, $errors);
        }

        return new RequestValidationResult(
            true,
            $this->operationId($operation),
            $match['template'],
            $method,
            $errors,
            $currentRequest,
        );
    }

    public function validateRequest(ServerRequestInterface $request): RequestValidationResult
    {
        return $this->validate($request);
    }

    public function validateResponse(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseValidationResult {
        $method = strtoupper($request->getMethod());
        $path = $request->getUri()->getPath();

        if ($path === '') {
            $path = '/';
        }

        $match = $this->compiled->find($method, $path);

        if ($match === null) {
            return new ResponseValidationResult(
                false,
                null,
                null,
                null,
                $response->getStatusCode(),
                [],
            );
        }

        $operation = $match['operation'];
        $status = $response->getStatusCode();
        $errors = [];
        $responseSpec = $this->selectResponseSpec($operation, $status);

        if ($responseSpec === null) {
            $errors[] = new ValidationError(
                ValidationError::LOCATION_RESPONSE,
                '/response/status',
                'response.status',
                'Response status ' . $status . ' is not documented for '
                    . $match['method'] . ' ' . $match['template'],
            );

            return new ResponseValidationResult(
                true,
                $this->operationId($operation),
                $match['template'],
                $match['method'],
                $status,
                $errors,
            );
        }

        if (!$this->responseMayHaveBody($match['method'], $status)) {
            return new ResponseValidationResult(
                true,
                $this->operationId($operation),
                $match['template'],
                $match['method'],
                $status,
                [],
            );
        }

        $warnings = [];
        $contentType = $this->baseMediaType($response->getHeaderLine('Content-Type'));
        $content = $responseSpec['content'] ?? null;

        if (!is_array($content) || $content === []) {
            $warnings[] = 'Response content schema is not documented for '
                . $match['method'] . ' ' . $match['template'] . ' ' . $status;

            return new ResponseValidationResult(
                true,
                $this->operationId($operation),
                $match['template'],
                $match['method'],
                $status,
                [],
                $warnings,
            );
        }

        $media = $contentType === '' ? null : $this->selectMedia($contentType, $content, false);

        if ($media === null) {
            $errors[] = new ValidationError(
                ValidationError::LOCATION_RESPONSE,
                '/response/content-type',
                'response.content-type',
                'Response Content-Type "' . ($contentType === '' ? '(missing)' : $contentType)
                    . '" is not documented for ' . $match['method'] . ' ' . $match['template']
                    . '; expected one of: ' . implode(', ', array_keys($content)),
            );

            return new ResponseValidationResult(
                true,
                $this->operationId($operation),
                $match['template'],
                $match['method'],
                $status,
                $errors,
                $warnings,
            );
        }

        if (!$this->isJsonMediaType($media['mediaType'])) {
            $warnings[] = 'Response media type "' . $media['mediaType']
                . '" is not JSON; body schema validation was skipped';

            return new ResponseValidationResult(
                true,
                $this->operationId($operation),
                $match['template'],
                $match['method'],
                $status,
                [],
                $warnings,
            );
        }

        $schema = self::schemaArray($media['media']['schema'] ?? null);

        if ($schema === null) {
            $warnings[] = 'Response media type "' . $media['mediaType']
                . '" has no schema; body validation was skipped';

            return new ResponseValidationResult(
                true,
                $this->operationId($operation),
                $match['template'],
                $match['method'],
                $status,
                [],
                $warnings,
            );
        }

        $body = $this->readSeekableBody($response->getBody());
        $contents = $body['contents'];

        if ($contents === null) {
            $errors[] = new ValidationError(
                ValidationError::LOCATION_RESPONSE,
                '/response/body',
                'response.body',
                'Response body stream is not seekable or readable; cannot validate response',
            );

            return new ResponseValidationResult(
                true,
                $this->operationId($operation),
                $match['template'],
                $match['method'],
                $status,
                $errors,
                $warnings,
            );
        }

        if (trim($contents) === '') {
            $errors[] = new ValidationError(
                ValidationError::LOCATION_RESPONSE,
                '/response',
                'response',
                'Response body is empty, expected JSON',
            );

            return new ResponseValidationResult(
                true,
                $this->operationId($operation),
                $match['template'],
                $match['method'],
                $status,
                $errors,
            );
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $errors[] = new ValidationError(
                ValidationError::LOCATION_RESPONSE,
                '/response',
                'response',
                'Response body is not valid JSON: ' . $exception->getMessage(),
            );

            return new ResponseValidationResult(
                true,
                $this->operationId($operation),
                $match['template'],
                $match['method'],
                $status,
                $errors,
            );
        }

        foreach ($this->schemaValidator->validate($decoded, $schema, '/response', 'response') as $error) {
            $errors[] = $error;
        }

        return new ResponseValidationResult(
            true,
            $this->operationId($operation),
            $match['template'],
            $match['method'],
            $status,
            $errors,
        );
    }

    /**
     * @param array<string, mixed> $operation
     * @return array<string, mixed>|null
     */
    private function selectResponseSpec(array $operation, int $status): ?array
    {
        $responses = $operation['responses'] ?? null;

        if (!is_array($responses)) {
            return null;
        }

        $statusCode = (string) $status;
        $range = $statusCode[0] . 'XX';
        $default = null;

        foreach ($responses as $key => $candidate) {
            if (!is_array($candidate)) {
                continue;
            }

            $normalized = strtoupper((string) $key);

            if ($normalized === $statusCode) {
                /** @var array<string, mixed> $candidate */
                return $this->compiled->resolve($candidate);
            }

            if ($normalized === $range) {
                /** @var array<string, mixed> $candidate */
                $default = $this->compiled->resolve($candidate);
            }

            if ($normalized === 'DEFAULT') {
                $default ??= $this->compiled->resolve($candidate);
            }
        }

        return $default;
    }

    private function responseMayHaveBody(string $method, int $status): bool
    {
        if ($method === 'HEAD') {
            return false;
        }

        if ($status < 200 || $status === 204 || $status === 205 || $status === 304) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $pathItem
     * @param array<string, mixed> $operation
     * @return list<array<string, mixed>>
     */
    private function collectParameters(array $pathItem, array $operation): array
    {
        $collected = [];

        foreach ([$pathItem['parameters'] ?? null, $operation['parameters'] ?? null] as $list) {
            if (!is_array($list)) {
                continue;
            }

            foreach ($list as $parameter) {
                if (!is_array($parameter)) {
                    continue;
                }

                /** @var array<string, mixed> $resolved */
                $resolved = $this->compiled->resolve($parameter);
                $name = $resolved['name'] ?? null;
                $in = $resolved['in'] ?? null;

                if (!is_string($name) || $name === '' || !is_string($in) || $in === '') {
                    continue;
                }

                $collected[$in . ':' . $name] = $resolved;
            }
        }

        return array_values($collected);
    }

    /**
     * @param array<string, mixed> $parameter
     * @param array<string, string> $pathParams
     * @param array<string, list<string>> $query
     * @param array<string, true> $duplicateQueryNames
     * @param array<string, string> $cookies
     * @param list<ValidationError> $errors
     */
    private function validateParameter(
        array $parameter,
        ServerRequestInterface $request,
        array $pathParams,
        array $query,
        array $duplicateQueryNames,
        array $cookies,
        array &$errors,
    ): void {
        $name = (string) $parameter['name'];
        $in = (string) $parameter['in'];

        if (!in_array($in, ['path', 'query', 'header', 'cookie'], true)) {
            return;
        }

        $values = match ($in) {
            'path' => array_key_exists($name, $pathParams) ? [$pathParams[$name]] : null,
            'query' => $query[$name] ?? null,
            'header' => $request->hasHeader($name) ? [$request->getHeaderLine($name)] : null,
            default => array_key_exists($name, $cookies) ? [$cookies[$name]] : null,
        };

        $pointer = '/' . $in . '/' . self::escapePointerToken($name);
        $field = $in . '.' . $name;
        $required = $in === 'path' || ($parameter['required'] ?? false) === true;

        if ($values === null) {
            if ($required) {
                $errors[] = new ValidationError(
                    $in,
                    $pointer,
                    $field,
                    'Required ' . $in . ' parameter "' . $name . '" is missing',
                );
            }

            return;
        }

        $schema = self::schemaArray($parameter['schema'] ?? null);

        if ($in === 'query' && isset($duplicateQueryNames[$name])) {
            $duplicateIsArray = false;

            if ($schema !== null) {
                $duplicateResolved = $this->compiled->resolve($schema);
                $duplicateTypes = self::schemaTypes($duplicateResolved);
                $duplicateIsArray = in_array('array', $duplicateTypes, true)
                    || (isset($duplicateResolved['items']) && is_array($duplicateResolved['items']));
            }

            if (!$duplicateIsArray) {
                $errors[] = new ValidationError(
                    $in,
                    $pointer,
                    $field,
                    'Duplicate ' . $in . ' parameter "' . $name . '" is not allowed',
                );

                return;
            }
        }

        if ($schema === null) {
            $content = $parameter['content'] ?? null;

            if (is_array($content)) {
                $media = $this->selectMedia('application/json', $content, true);
                $contentSchema = $media !== null ? self::schemaArray($media['media']['schema'] ?? null) : null;

                if ($contentSchema !== null) {
                    $decoded = $this->decodeJson($values[0]);

                    if ($decoded['ok']) {
                        foreach ($this->schemaValidator->validate($decoded['value'], $contentSchema, $pointer, $field) as $error) {
                            $errors[] = $error;
                        }
                    } else {
                        $errors[] = new ValidationError(
                            $in,
                            $pointer,
                            $field,
                            'Parameter "' . $name . '" is not valid JSON: ' . $decoded['error'],
                        );
                    }
                }
            }

            return;
        }

        $resolved = $this->compiled->resolve($schema);
        $types = self::schemaTypes($resolved);
        $isArray = in_array('array', $types, true)
            || (isset($resolved['items']) && is_array($resolved['items']));
        $style = is_string($parameter['style'] ?? null)
            ? $parameter['style']
            : (in_array($in, ['query', 'cookie'], true) ? 'form' : 'simple');
        $explode = array_key_exists('explode', $parameter)
            ? $parameter['explode'] === true
            : $style === 'form';

        $coerced = null;
        $coercionOk = true;

        if ($isArray) {
            $rawItems = $this->splitArrayValues($values, $style, $explode);
            $itemsSchema = is_array($resolved['items'] ?? null) ? $resolved['items'] : [];
            /** @var array<string, mixed> $itemsSchema */
            $coercedItems = [];

            foreach ($rawItems as $index => $rawItem) {
                $coercion = $this->coerceValue(
                    $rawItem,
                    $itemsSchema,
                    $in,
                    $pointer . '/' . $index,
                    $field . '.' . $index,
                    $errors,
                );

                if (!$coercion['ok']) {
                    $coercionOk = false;
                    continue;
                }

                $coercedItems[] = $coercion['value'];
            }

            $coerced = $coercedItems;
        } else {
            $raw = $values[0];
            $coercion = $this->coerceValue($raw, $resolved, $in, $pointer, $field, $errors);
            $coercionOk = $coercion['ok'];
            $coerced = $coercion['value'];
        }

        if (!$coercionOk) {
            return;
        }

        foreach ($this->schemaValidator->validate($coerced, $schema, $pointer, $field) as $error) {
            $errors[] = $error;
        }
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function splitArrayValues(array $values, string $style, bool $explode): array
    {
        if ($style === 'form' && $explode) {
            return $values;
        }

        $separator = match ($style) {
            'spaceDelimited' => ' ',
            'pipeDelimited' => '|',
            default => ',',
        };

        $result = [];

        foreach ($values as $value) {
            if ($value === '') {
                $result[] = '';
                continue;
            }

            foreach (explode($separator, $value) as $part) {
                $result[] = $part;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<ValidationError> $errors
     * @return array{ok: bool, value: mixed}
     */
    private function coerceValue(
        string $raw,
        array $schema,
        string $location,
        string $pointer,
        string $field,
        array &$errors,
    ): array {
        $resolved = $this->compiled->resolve($schema);
        $types = self::schemaTypes($resolved);
        $type = null;

        foreach ($types as $candidate) {
            if ($candidate !== 'null') {
                $type = strtolower($candidate);
                break;
            }
        }

        if ($type === null) {
            if ($types === ['null']) {
                if ($raw === '' || strtolower($raw) === 'null') {
                    return ['ok' => true, 'value' => null];
                }
            }

            return ['ok' => true, 'value' => $raw];
        }

        if ($type === 'string') {
            return ['ok' => true, 'value' => $raw];
        }

        if ($type === 'integer') {
            $trimmed = trim($raw);

            if (preg_match('/^[+-]?\d+$/D', $trimmed) === 1) {
                return ['ok' => true, 'value' => (int) $trimmed];
            }

            $errors[] = new ValidationError(
                $location,
                $pointer,
                $field,
                'Value "' . $raw . '" must be an integer',
            );

            return ['ok' => false, 'value' => null];
        }

        if ($type === 'number') {
            $trimmed = trim($raw);

            if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/D', $trimmed) === 1) {
                return ['ok' => true, 'value' => (float) $trimmed];
            }

            $errors[] = new ValidationError(
                $location,
                $pointer,
                $field,
                'Value "' . $raw . '" must be a number',
            );

            return ['ok' => false, 'value' => null];
        }

        if ($type === 'boolean') {
            $normalized = strtolower(trim($raw));

            if (in_array($normalized, ['true', '1'], true)) {
                return ['ok' => true, 'value' => true];
            }

            if (in_array($normalized, ['false', '0'], true)) {
                return ['ok' => true, 'value' => false];
            }

            $errors[] = new ValidationError(
                $location,
                $pointer,
                $field,
                'Value "' . $raw . '" must be a boolean',
            );

            return ['ok' => false, 'value' => null];
        }

        if ($type === 'null') {
            if ($raw === '' || strtolower($raw) === 'null') {
                return ['ok' => true, 'value' => null];
            }

            $errors[] = new ValidationError(
                $location,
                $pointer,
                $field,
                'Value "' . $raw . '" must be null',
            );

            return ['ok' => false, 'value' => null];
        }

        return ['ok' => true, 'value' => $raw];
    }

    /**
     * @param array<string, mixed> $operation
     * @param list<ValidationError> $errors
     */
    private function validateBody(
        array $operation,
        ServerRequestInterface $request,
        array &$errors,
    ): ServerRequestInterface {
        $requestBody = $operation['requestBody'] ?? null;

        if (!is_array($requestBody)) {
            return $request;
        }

        /** @var array<string, mixed> $requestBody */
        $requestBody = $this->compiled->resolve($requestBody);
        $required = ($requestBody['required'] ?? false) === true;
        $parsedBody = $request->getParsedBody();
        $currentRequest = $request;
        $hasBody = false;
        $rawBody = null;

        if ($parsedBody !== null) {
            $hasBody = true;
        } else {
            $read = $this->readRequestBody($request);
            $rawBody = $read['contents'];
            $currentRequest = $read['request'];
            $hasBody = trim($rawBody) !== '';
        }

        if (!$hasBody) {
            if ($required) {
                $errors[] = new ValidationError(
                    ValidationError::LOCATION_BODY,
                    '/body',
                    'body',
                    'Request body is required',
                );
            }

            return $currentRequest;
        }

        $content = $requestBody['content'] ?? null;

        if (!is_array($content) || $content === []) {
            return $currentRequest;
        }

        $contentType = $this->baseMediaType($request->getHeaderLine('Content-Type'));
        $media = $this->selectMedia($contentType, $content, $contentType === '');

        if ($media === null) {
            if ($contentType !== '') {
                $errors[] = new ValidationError(
                    ValidationError::LOCATION_HEADER,
                    '/header/content-type',
                    'header.content-type',
                    'Unsupported Content-Type "' . $contentType . '"; expected one of: '
                        . implode(', ', array_keys($content)),
                );
            }

            return $currentRequest;
        }

        if (!$this->isJsonMediaType($media['mediaType'])) {
            return $currentRequest;
        }

        if ($parsedBody !== null) {
            $decodedValue = self::normalizeValue($parsedBody);
        } else {
            $decoded = $this->decodeJson($rawBody);

            if (!$decoded['ok']) {
                $errors[] = new ValidationError(
                    ValidationError::LOCATION_BODY,
                    '/body',
                    'body',
                    'Request body is not valid JSON: ' . $decoded['error'],
                );

                return $currentRequest;
            }

            $decodedValue = $decoded['value'];
        }

        $schema = self::schemaArray($media['media']['schema'] ?? null);

        if ($schema === null) {
            return $currentRequest;
        }

        foreach ($this->schemaValidator->validate($decodedValue, $schema, '/body', 'body') as $error) {
            $errors[] = $error;
        }

        return $currentRequest;
    }

    /**
     * @return array{contents: string, request: ServerRequestInterface}
     */
    private function readRequestBody(ServerRequestInterface $request): array
    {
        $stream = $request->getBody();

        if (!$stream->isReadable()) {
            return ['contents' => '', 'request' => $request];
        }

        if ($stream->isSeekable()) {
            try {
                $position = $stream->tell();
                $stream->rewind();
                $contents = $stream->getContents();
                $stream->seek($position);

                return ['contents' => $contents, 'request' => $request];
            } catch (Throwable) {
                // Fall through to the non-seekable strategy.
            }
        }

        try {
            $contents = $stream->getContents();
        } catch (Throwable) {
            $contents = '';
        }

        return ['contents' => $contents, 'request' => $request->withBody(new Stream($contents))];
    }

    /**
     * @return array{contents: string}|array{contents: null}
     */
    private function readSeekableBody(StreamInterface $stream): array
    {
        if (!$stream->isReadable() || !$stream->isSeekable()) {
            return ['contents' => null];
        }

        try {
            $position = $stream->tell();
            $stream->rewind();
            $contents = $stream->getContents();
            $stream->seek($position);

            return ['contents' => $contents];
        } catch (Throwable) {
            return ['contents' => null];
        }
    }

    /**
     * @return array{ok: bool, value: mixed, error: string}
     */
    private function decodeJson(string $raw): array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return ['ok' => true, 'value' => $decoded, 'error' => ''];
        } catch (JsonException $exception) {
            return ['ok' => false, 'value' => null, 'error' => $exception->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $content
     * @return array{mediaType: string, media: array<string, mixed>}|null
     */
    private function selectMedia(string $contentType, array $content, bool $allowFallback): ?array
    {
        $jsonFallback = null;
        $anyFallback = null;

        foreach ($content as $key => $media) {
            if (!is_array($media)) {
                continue;
            }

            $mediaType = strtolower((string) $key);
            /** @var array<string, mixed> $media */
            $entry = ['mediaType' => $mediaType, 'media' => $media];

            if ($contentType !== '' && $this->mediaTypeMatches($contentType, $mediaType)) {
                return $entry;
            }

            if ($jsonFallback === null && str_contains($mediaType, 'json')) {
                $jsonFallback = $entry;
            }

            $anyFallback ??= $entry;
        }

        if (!$allowFallback && $contentType !== '') {
            return null;
        }

        return $jsonFallback ?? $anyFallback;
    }

    private function mediaTypeMatches(string $actual, string $pattern): bool
    {
        if ($pattern === '*/*') {
            return true;
        }

        $actualParts = explode('/', $actual, 2);
        $patternParts = explode('/', $pattern, 2);

        if (count($actualParts) !== 2 || count($patternParts) !== 2) {
            return $actual === $pattern;
        }

        [$actualType, $actualSubtype] = $actualParts;
        [$patternType, $patternSubtype] = $patternParts;

        if ($patternType !== '*' && $patternType !== $actualType) {
            return false;
        }

        if ($patternSubtype === '*') {
            return true;
        }

        if (str_starts_with($patternSubtype, '*+')) {
            return str_ends_with($actualSubtype, substr($patternSubtype, 1));
        }

        return $patternSubtype === $actualSubtype;
    }

    private function isJsonMediaType(string $contentType): bool
    {
        return $contentType === 'application/json'
            || (str_ends_with($contentType, '+json') && str_contains($contentType, '/'));
    }

    private function baseMediaType(string $header): string
    {
        $base = trim(explode(';', $header, 2)[0]);

        return strtolower($base);
    }

    /**
     * @return array{values: array<string, list<string>>, duplicates: array<string, true>}
     */
    private function parseQuery(ServerRequestInterface $request): array
    {
        $pairs = [];

        foreach ($request->getQueryParams() as $name => $value) {
            if (!is_string($name)) {
                continue;
            }

            if (is_array($value)) {
                $pairs[$name] = [];

                foreach ($value as $item) {
                    if (is_scalar($item)) {
                        $pairs[$name][] = (string) $item;
                    }
                }

                continue;
            }

            if (is_scalar($value)) {
                $pairs[$name] = [(string) $value];
            }
        }

        $duplicates = [];
        $raw = $this->parseRawQuery($request->getUri()->getQuery());

        foreach ($raw as $name => $rawValues) {
            if (count($rawValues) < 2 || !isset($pairs[$name])) {
                continue;
            }

            $last = $rawValues[count($rawValues) - 1];

            if (count($pairs[$name]) === 1 && $pairs[$name][0] === $last) {
                $pairs[$name] = $rawValues;
                $duplicates[$name] = true;
            }
        }

        return ['values' => $pairs, 'duplicates' => $duplicates];
    }

    /**
     * @return array<string, list<string>>
     */
    private function parseRawQuery(string $query): array
    {
        if ($query === '') {
            return [];
        }

        $pairs = [];

        foreach (explode('&', $query) as $part) {
            if ($part === '') {
                continue;
            }

            $equals = strpos($part, '=');
            $rawName = $equals === false ? $part : substr($part, 0, $equals);
            $rawValue = $equals === false ? '' : substr($part, $equals + 1);
            $name = urldecode($rawName);

            if ($name === '') {
                continue;
            }

            $pairs[$name][] = urldecode($rawValue);
        }

        return $pairs;
    }

    /**
     * @return array<string, string>
     */
    private function parseCookies(ServerRequestInterface $request): array
    {
        $cookies = [];

        foreach ($request->getCookieParams() as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $cookies[$name] = (string) $value;
            }
        }

        if ($cookies !== []) {
            return $cookies;
        }

        foreach ($request->getHeader('Cookie') as $line) {
            foreach (explode(';', $line) as $pair) {
                $equals = strpos($pair, '=');

                if ($equals === false) {
                    continue;
                }

                $name = trim(substr($pair, 0, $equals));
                $value = trim(substr($pair, $equals + 1));
                $value = trim($value, '"');

                if ($name !== '') {
                    $cookies[$name] = urldecode($value);
                }
            }
        }

        return $cookies;
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private static function schemaTypes(array $schema): array
    {
        $type = $schema['type'] ?? null;

        if (is_string($type)) {
            return [$type];
        }

        if (is_array($type)) {
            $types = [];

            foreach ($type as $item) {
                if (is_string($item)) {
                    $types[] = $item;
                }
            }

            return $types;
        }

        if (is_array($schema['oneOf'] ?? null) || is_array($schema['anyOf'] ?? null)) {
            $types = [];

            foreach (($schema['oneOf'] ?? $schema['anyOf'] ?? []) as $member) {
                if (!is_array($member)) {
                    continue;
                }

                $memberType = $member['type'] ?? null;

                if (is_string($memberType) && !in_array($memberType, $types, true)) {
                    $types[] = $memberType;
                }
            }

            return $types;
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function schemaArray(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $schema = [];

        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                return null;
            }

            $schema[$key] = $item;
        }

        return $schema;
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $normalized[$key] = self::normalizeValue($item);
            }

            return $normalized;
        }

        return $value;
    }

    private static function escapePointerToken(string $token): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $token);
    }

    /**
     * @param array<string, mixed> $operation
     */
    private function operationId(array $operation): ?string
    {
        $operationId = $operation['operationId'] ?? null;

        return is_string($operationId) && $operationId !== '' ? $operationId : null;
    }

    /**
     * @param Document|OpenApi|OpenApiGenerator|array<string, mixed>|string $source
     * @return array<string, mixed>
     */
    private static function loadDocument(
        Document|OpenApi|OpenApiGenerator|array|string $source,
        ?string $compiledCacheDirectory,
    ): array {
        if ($source instanceof Document) {
            return $source->toArray();
        }

        if ($source instanceof OpenApi) {
            return $source->toArray();
        }

        if ($source instanceof OpenApiGenerator) {
            return $source->toArray();
        }

        if (is_array($source)) {
            /** @var array<string, mixed> $source */
            return $source;
        }

        if (is_file($source)) {
            return self::loadJsonFile($source, $compiledCacheDirectory);
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'Invalid OpenAPI JSON document: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('OpenAPI document must decode to a JSON object');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadJsonFile(string $path, ?string $cacheDirectory): array
    {
        $realPath = realpath($path);
        $sourcePath = $realPath !== false ? $realPath : $path;
        $contents = file_get_contents($sourcePath);

        if ($contents === false) {
            throw new RuntimeException('Unable to read OpenAPI document: ' . $sourcePath);
        }

        $sourceHash = hash('sha256', $contents);
        $cacheFile = null;

        if ($cacheDirectory !== null && $cacheDirectory !== '') {
            $cacheFile = rtrim($cacheDirectory, "/\\")
                . DIRECTORY_SEPARATOR
                . 'openapi-' . sha1($sourcePath) . '.json';
            $cached = self::readCompiledCache($cacheFile, $sourceHash);

            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'Invalid OpenAPI JSON document "' . $sourcePath . '": ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('OpenAPI document must decode to a JSON object');
        }

        /** @var array<string, mixed> $decoded */
        if ($cacheFile !== null) {
            self::writeCompiledCache($cacheFile, $sourceHash, $decoded);
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readCompiledCache(string $cacheFile, string $sourceHash): ?array
    {
        $directory = dirname($cacheFile);

        if (!self::isTrustedPrivateDirectory($directory) || is_link($cacheFile) || !is_file($cacheFile)) {
            return null;
        }

        $stat = self::quietMixed(static fn (): mixed => lstat($cacheFile));

        if (!is_array($stat) || !self::isTrustedCacheStat($stat)) {
            return null;
        }

        $handle = self::quietMixed(static fn (): mixed => fopen($cacheFile, 'rb'));

        if (!is_resource($handle)) {
            return null;
        }

        try {
            $openedStat = self::quietMixed(static fn (): mixed => fstat($handle));

            if (
                !is_array($openedStat)
                || !self::isTrustedCacheStat($openedStat)
                || (int) ($openedStat['ino'] ?? -1) !== (int) ($stat['ino'] ?? -2)
                || (int) ($openedStat['dev'] ?? -1) !== (int) ($stat['dev'] ?? -2)
            ) {
                return null;
            }

            $contents = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        if (!is_string($contents)) {
            return null;
        }

        try {
            /** @var mixed $envelope */
            $envelope = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($envelope)) {
            return null;
        }

        if (($envelope['format'] ?? null) !== 1 || !is_string($envelope['sourceSha256'] ?? null)) {
            return null;
        }

        if (!hash_equals($envelope['sourceSha256'], $sourceHash)) {
            return null;
        }

        $document = $envelope['document'] ?? null;

        if (!is_array($document)) {
            return null;
        }

        /** @var array<string, mixed> $document */
        return $document;
    }

    /**
     * @param array<string, mixed> $document
     */
    private static function writeCompiledCache(string $cacheFile, string $sourceHash, array $document): void
    {
        $directory = dirname($cacheFile);

        if (!self::ensurePrivateCacheDirectory($directory)) {
            return;
        }

        try {
            $encoded = json_encode([
                'format' => 1,
                'sourceSha256' => $sourceHash,
                'document' => $document,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            return;
        }

        $temporary = $cacheFile . '.' . bin2hex(random_bytes(6)) . '.tmp';

        try {
            if (self::quietIntOrFalse(static fn (): int|false => file_put_contents($temporary, $encoded, LOCK_EX)) === false) {
                return;
            }

            self::quietBool(static fn (): bool => chmod($temporary, 0600));
            $tempStat = self::quietMixed(static fn (): mixed => lstat($temporary));

            if (!is_array($tempStat) || !self::isTrustedCacheStat($tempStat)) {
                return;
            }

            if (!self::quietBool(static fn (): bool => rename($temporary, $cacheFile))) {
                return;
            }

            self::quietBool(static fn (): bool => chmod($cacheFile, 0600));
        } finally {
            if (is_file($temporary) || is_link($temporary)) {
                self::quietBool(static fn (): bool => unlink($temporary));
            }
        }
    }

    private static function isTrustedPrivateDirectory(string $directory): bool
    {
        if (!self::hasNoSymlinkAncestors($directory) || is_link($directory) || !is_dir($directory)) {
            return false;
        }

        $stat = self::quietMixed(static fn (): mixed => lstat($directory));

        if (!is_array($stat)) {
            return false;
        }

        if ((((int) ($stat['mode'] ?? 0)) & 0170000) !== 0040000) {
            return false;
        }

        $uid = self::currentUserId();

        if ($uid === null || (int) ($stat['uid'] ?? -1) !== $uid) {
            return false;
        }

        return (((int) ($stat['mode'] ?? 0)) & 0077) === 0;
    }

    private static function ensurePrivateCacheDirectory(string $directory): bool
    {
        if (!self::hasNoSymlinkAncestors($directory) || is_link($directory)) {
            return false;
        }

        if (!is_dir($directory) && !self::quietBool(static fn (): bool => mkdir($directory, 0700, true)) && !is_dir($directory)) {
            return false;
        }

        $stat = self::quietMixed(static fn (): mixed => lstat($directory));

        if (!is_array($stat) || (((int) ($stat['mode'] ?? 0)) & 0170000) !== 0040000) {
            return false;
        }

        $uid = self::currentUserId();

        if ($uid === null || (int) ($stat['uid'] ?? -1) !== $uid) {
            return false;
        }

        if ((((int) ($stat['mode'] ?? 0)) & 0077) !== 0) {
            self::quietBool(static fn (): bool => chmod($directory, 0700));
            clearstatcache(true, $directory);
            $stat = self::quietMixed(static fn (): mixed => lstat($directory));

            if (!is_array($stat) || (((int) ($stat['mode'] ?? 0)) & 0077) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int|string, mixed> $stat
     */
    private static function isTrustedCacheStat(array $stat): bool
    {
        if ((((int) ($stat['mode'] ?? 0)) & 0170000) !== 0100000) {
            return false;
        }

        $uid = self::currentUserId();

        if ($uid === null || (int) ($stat['uid'] ?? -1) !== $uid) {
            return false;
        }

        return (((int) ($stat['mode'] ?? 0)) & 0077) === 0;
    }

    private static function currentUserId(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }

        if (function_exists('getmyuid')) {
            $uid = getmyuid();

            return is_int($uid) ? $uid : null;
        }

        return null;
    }

    private static function hasNoSymlinkAncestors(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);
        $isAbsolute = str_starts_with($normalized, '/');
        $parts = explode('/', ltrim($normalized, '/'));
        $current = $isAbsolute ? '' : null;

        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($current === null) {
                $current = $part;
            } elseif ($current === '') {
                $current = '/' . $part;
            } else {
                $current .= '/' . $part;
            }

            if (is_link($current)) {
                return false;
            }
        }

        return true;
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        $result = self::quietMixed($operation);

        return is_int($result) ? $result : false;
    }

    private static function quietBool(callable $operation): bool
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return (bool) $operation();
        } finally {
            \restore_error_handler();
        }
    }

    private static function quietMixed(callable $operation): mixed
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            \restore_error_handler();
        }
    }
}
