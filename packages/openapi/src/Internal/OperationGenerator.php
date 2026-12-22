<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use DateTimeInterface;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Renesans\OpenApi\Attribute\ApiHide;
use Renesans\OpenApi\Attribute\ApiOperation;
use Renesans\OpenApi\Attribute\ApiParam;
use Renesans\OpenApi\Attribute\ApiRequestBody;
use Renesans\OpenApi\Attribute\ApiResponse;
use Renesans\OpenApi\Attribute\ApiResponses;
use Renesans\OpenApi\Attribute\ApiSecurity;
use Renesans\OpenApi\Attribute\ApiTag;
use Renesans\OpenApi\OpenApiRoute;
use Renesans\OpenApi\SchemaGenerator;
use Renesans\Reflection\TypeMetadata;
use Throwable;

final class OperationGenerator
{
    /** @var array<string, true> */
    private array $usedOperationIds = [];

    /** @var array<string, list<object>> */
    private array $attributesCache = [];

    /** @var array<string, list<object>> */
    private array $classAttributesCache = [];

    /** @var array<string, array{path: string, params: list<string>, patterns: array<string, string>}> */
    private array $normalizedPathCache = [];

    /** @var array<string, ReflectionFunctionAbstract> */
    private array $handlerReflectionCache = [];

    public function __construct(
        private readonly SchemaGenerator $schemas,
    ) {
    }

    public function reset(): void
    {
        $this->usedOperationIds = [];
    }

    /**
     * @return array{path: string, method: string, operation: array<string, mixed>}|null
     */
    public function generate(OpenApiRoute $route): ?array
    {
        /** @var array<string, mixed> $metadata */
        $metadata = $route->metadata;

        if (($metadata['hidden'] ?? false) === true) {
            return null;
        }

        $pathInfo = $this->normalizePath($route->path);
        $path = $pathInfo['path'];

        $reflection = $this->resolveHandler($route->handler);
        $controllerClass = $reflection instanceof ReflectionMethod ? $reflection->getDeclaringClass() : null;

        if ($controllerClass !== null && $this->hasAttributeInstance($this->classAttributes($controllerClass), ApiHide::class)) {
            return null;
        }

        if ($reflection !== null && $this->hasAttributeInstance($this->attributesOf($reflection), ApiHide::class)) {
            return null;
        }

        $method = strtoupper($route->method);
        $operation = $this->buildOperation(
            $method,
            $path,
            $reflection,
            $controllerClass,
            $pathInfo['params'],
            $pathInfo['patterns'],
            $metadata,
        );

        return [
            'path' => $path,
            'method' => strtolower($method),
            'operation' => $operation,
        ];
    }

    /**
     * @return array{path: string, params: list<string>, patterns: array<string, string>}
     */
    public function normalizePath(string $path): array
    {
        if (isset($this->normalizedPathCache[$path])) {
            return $this->normalizedPathCache[$path];
        }

        $result = $this->normalizePathUncached($path);
        $this->normalizedPathCache[$path] = $result;

        return $result;
    }

    /**
     * @return array{path: string, params: list<string>, patterns: array<string, string>}
     */
    private function normalizePathUncached(string $path): array
    {
        $normalized = '';
        $params = [];
        $patterns = [];
        $length = strlen($path);
        $index = 0;

        while ($index < $length) {
            if ($path[$index] !== '{') {
                $normalized .= $path[$index];
                $index++;
                continue;
            }

            $depth = 1;
            $cursor = $index + 1;
            $escaped = false;

            while ($cursor < $length) {
                $char = $path[$cursor];

                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '{') {
                    $depth++;
                } elseif ($char === '}') {
                    $depth--;
                }

                if ($depth === 0) {
                    break;
                }

                $cursor++;
            }

            if ($depth !== 0) {
                $normalized .= substr($path, $index);
                break;
            }

            $inner = substr($path, $index + 1, $cursor - $index - 1);
            $colon = strpos($inner, ':');

            if ($colon === false) {
                $name = $inner;
                $pattern = null;
            } else {
                $name = substr($inner, 0, $colon);
                $pattern = substr($inner, $colon + 1);
            }

            if ($name === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1) {
                $normalized .= substr($path, $index, $cursor - $index + 1);
                $index = $cursor + 1;
                continue;
            }

            $normalized .= '{' . $name . '}';
            $params[] = $name;

            if ($pattern !== null && $pattern !== '' && $pattern !== '[^/]+') {
                $patterns[$name] = $pattern;
            }

            $index = $cursor + 1;
        }

        return [
            'path' => $normalized,
            'params' => array_values(array_unique($params)),
            'patterns' => $patterns,
        ];
    }

    /**
     * @param list<string> $pathParams
     * @param array<string, string> $pathPatterns
     * @param array<string, mixed> $metadata
     * @param ReflectionClass<object>|null $controllerClass
     * @return array<string, mixed>
     */
    private function buildOperation(
        string $method,
        string $path,
        ?ReflectionFunctionAbstract $reflection,
        ?ReflectionClass $controllerClass,
        array $pathParams,
        array $pathPatterns,
        array $metadata,
    ): array {
        $methodAttributes = $reflection !== null ? $this->attributesOf($reflection) : [];
        $classAttributes = $controllerClass !== null ? $this->classAttributes($controllerClass) : [];
        $contextClass = $controllerClass?->getName();
        $parameters = $reflection !== null ? $reflection->getParameters() : [];
        $controllerParameters = $this->indexParameters($parameters);
        $pathParamSet = $pathParams === [] ? [] : array_fill_keys($pathParams, true);
        [$parameterSpecs, $consumedParams] = $this->collectParameterSpecs(
            $classAttributes,
            $methodAttributes,
            $parameters,
            $controllerParameters,
            $pathParams,
        );
        $builtParameters = $this->buildAttributeParameters($parameterSpecs, $pathParams, $contextClass);
        [$bodyParam, $bodyParamAttribute, $implicitParameters] = $this->collectImplicitParameters(
            $parameters,
            $consumedParams,
            $pathParamSet,
            $pathPatterns,
            $contextClass,
        );

        foreach ($implicitParameters as $key => $parameter) {
            $builtParameters[$key] = $parameter;
        }

        $builtParameters = $this->appendMissingPathParameters($builtParameters, $pathParams, $pathPatterns);
        $operationAttributes = $this->firstInstance($methodAttributes, ApiOperation::class);
        $operation = [];
        $operation['operationId'] = $this->resolveOperationId($metadata, $operationAttributes, $method, $path);
        $summary = $this->resolveSummary($metadata, $operationAttributes);

        if ($summary !== null) {
            $operation['summary'] = $summary;
        }

        $description = $this->resolveDescription($metadata, $operationAttributes);

        if ($description !== null) {
            $operation['description'] = $description;
        }

        $tags = $this->resolveTags($metadata, $operationAttributes, $methodAttributes, $classAttributes);

        if ($tags !== []) {
            $operation['tags'] = $tags;
        }

        if ($this->resolveDeprecated($metadata, $operationAttributes)) {
            $operation['deprecated'] = true;
        }

        $security = $this->resolveSecurity($metadata, $operationAttributes, $methodAttributes, $classAttributes);

        if ($security !== null) {
            $operation['security'] = $security;
        }

        if ($builtParameters !== []) {
            $operation['parameters'] = array_values($builtParameters);
        }

        $requestBody = $this->buildRequestBody(
            $classAttributes,
            $methodAttributes,
            $bodyParam,
            $bodyParamAttribute,
            $contextClass,
        );
        $requestBody = $this->applyRequestBodyMetadata($requestBody, $metadata);

        if ($requestBody !== null) {
            $operation['requestBody'] = $requestBody;
        }

        $responses = $this->buildResponses(
            $classAttributes,
            $methodAttributes,
            $reflection !== null ? $reflection->getReturnType() : null,
            $method,
            $contextClass,
        );
        $operation['responses'] = $this->applyResponseMetadata($responses, $metadata);

        return $this->applyParameterMetadata($operation, $metadata);
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @return array<string, ReflectionParameter>
     */
    private function indexParameters(array $parameters): array
    {
        $controllerParameters = [];

        foreach ($parameters as $parameter) {
            $controllerParameters[$parameter->getName()] = $parameter;
        }

        return $controllerParameters;
    }

    /**
     * @param list<object> $classAttributes
     * @param list<object> $methodAttributes
     * @param list<ReflectionParameter> $parameters
     * @param array<string, ReflectionParameter> $controllerParameters
     * @param list<string> $pathParams
     * @return array{
     *     array<string, array{attribute: ApiParam, param: ReflectionParameter|null}>,
     *     array<string, true>
     * }
     */
    private function collectParameterSpecs(
        array $classAttributes,
        array $methodAttributes,
        array $parameters,
        array $controllerParameters,
        array $pathParams,
    ): array {
        /** @var array<string, array{attribute: ApiParam, param: ReflectionParameter|null}> $parameterSpecs */
        $parameterSpecs = [];
        $consumedParams = [];

        foreach ($classAttributes as $attribute) {
            if ($attribute instanceof ApiParam) {
                $key = $this->parameterKey($attribute, $pathParams);

                if (!array_key_exists($key, $parameterSpecs)) {
                    $parameterSpecs[$key] = ['attribute' => $attribute, 'param' => $controllerParameters[$attribute->name] ?? null];
                }
            }
        }

        foreach ($methodAttributes as $attribute) {
            if ($attribute instanceof ApiParam) {
                $key = $this->parameterKey($attribute, $pathParams);
                $parameterSpecs[$key] = ['attribute' => $attribute, 'param' => $controllerParameters[$attribute->name] ?? null];
            }
        }

        foreach ($parameters as $parameter) {
            foreach ($this->attributesOf($parameter) as $attribute) {
                if ($attribute instanceof ApiParam) {
                    $key = $this->parameterKey($attribute, $pathParams);
                    $parameterSpecs[$key] = ['attribute' => $attribute, 'param' => $parameter];
                    $consumedParams[$parameter->getName()] = true;
                }
            }
        }

        foreach ($parameterSpecs as $spec) {
            $consumedParams[$spec['attribute']->name] = true;
        }

        return [$parameterSpecs, $consumedParams];
    }

    /**
     * @param array<string, array{attribute: ApiParam, param: ReflectionParameter|null}> $parameterSpecs
     * @param list<string> $pathParams
     * @return array<string, array<string, mixed>>
     */
    private function buildAttributeParameters(
        array $parameterSpecs,
        array $pathParams,
        ?string $contextClass,
    ): array {
        $builtParameters = [];

        foreach ($parameterSpecs as $key => $spec) {
            /** @var ApiParam $attribute */
            $attribute = $spec['attribute'];
            /** @var ReflectionParameter|null $controllerParameter */
            $controllerParameter = $spec['param'];
            $in = $this->resolveParamLocation($attribute, $pathParams);
            $schema = $this->parameterSchema($attribute, $controllerParameter, $contextClass);
            $required = $in === 'path' ? true : ($attribute->required ?? false);
            $parameter = [
                'name' => $attribute->name,
                'in' => $in,
                'required' => $required,
                'schema' => $schema,
            ];

            if ($attribute->description !== null) {
                $parameter['description'] = $attribute->description;
            }

            if ($attribute->deprecated) {
                $parameter['deprecated'] = true;
            }

            $builtParameters[$key] = $parameter;
        }

        return $builtParameters;
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @param array<string, true> $consumedParams
     * @param array<string, true> $pathParamSet
     * @param array<string, string> $pathPatterns
     * @return array{ReflectionParameter|null, ApiRequestBody|null, array<string, array<string, mixed>>}
     */
    private function collectImplicitParameters(
        array $parameters,
        array &$consumedParams,
        array $pathParamSet,
        array $pathPatterns,
        ?string $contextClass,
    ): array {
        $bodyParam = null;
        $bodyParamAttribute = null;
        $implicitParameters = [];

        foreach ($parameters as $parameter) {
            $paramAttributes = $this->attributesOf($parameter);
            $requestBodyAttr = $this->firstInstance($paramAttributes, ApiRequestBody::class);
            $paramAttr = $this->firstInstance($paramAttributes, ApiParam::class);

            if ($requestBodyAttr instanceof ApiRequestBody) {
                $bodyParam = $parameter;
                $bodyParamAttribute = $requestBodyAttr;
                $consumedParams[$parameter->getName()] = true;
                continue;
            }

            if (isset($consumedParams[$parameter->getName()])) {
                continue;
            }

            if ($paramAttr instanceof ApiParam) {
                continue;
            }

            $type = $parameter->getType();

            if ($this->isRequestType($type)) {
                $consumedParams[$parameter->getName()] = true;
                continue;
            }

            if (isset($pathParamSet[$parameter->getName()])) {
                $schema = $type !== null
                    ? $this->schemas->schemaForTypeMetadata($this->typeMetadata($type), null, $contextClass ?? $this->parameterContext($parameter))
                    : $this->pathParamSchema($pathPatterns[$parameter->getName()] ?? null);
                $schema = $this->applyPathPatternSchema($schema, $pathPatterns[$parameter->getName()] ?? null, $type);
                $implicitParameters['path:' . $parameter->getName()] = [
                    'name' => $parameter->getName(),
                    'in' => 'path',
                    'required' => true,
                    'schema' => $schema,
                ];
                continue;
            }

            if ($this->isDtoType($type)) {
                if ($bodyParam === null) {
                    $bodyParam = $parameter;
                }

                continue;
            }

            if ($type !== null) {
                $schema = $this->schemas->schemaForTypeMetadata($this->typeMetadata($type), null, $contextClass ?? $this->parameterContext($parameter));
                $required = !$parameter->isOptional() && !$parameter->allowsNull();
                $parameterData = [
                    'name' => $parameter->getName(),
                    'in' => 'query',
                    'required' => $required,
                    'schema' => $schema,
                ];

                if ($parameter->isDefaultValueAvailable()) {
                    try {
                        $default = $this->normalizeScalar($parameter->getDefaultValue());

                        if ($default['ok'] && $default['value'] !== null) {
                            $schema['default'] = $default['value'];
                            $parameterData['schema'] = $schema;
                        }
                    } catch (Throwable) {
                        // Unnormalizable default value is omitted from the generated schema.
                    }
                }

                $implicitParameters['query:' . $parameter->getName()] = $parameterData;
            }
        }

        return [$bodyParam, $bodyParamAttribute, $implicitParameters];
    }

    /**
     * @param array<string, array<string, mixed>> $builtParameters
     * @param list<string> $pathParams
     * @param array<string, string> $pathPatterns
     * @return array<string, array<string, mixed>>
     */
    private function appendMissingPathParameters(
        array $builtParameters,
        array $pathParams,
        array $pathPatterns,
    ): array {
        foreach ($pathParams as $pathParam) {
            if (!isset($builtParameters['path:' . $pathParam])) {
                $builtParameters['path:' . $pathParam] = [
                    'name' => $pathParam,
                    'in' => 'path',
                    'required' => true,
                    'schema' => $this->pathParamSchema($pathPatterns[$pathParam] ?? null),
                ];
            }
        }

        return $builtParameters;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function resolveOperationId(
        array $metadata,
        ?ApiOperation $operationAttributes,
        string $method,
        string $path,
    ): string {
        if (array_key_exists('operationId', $metadata) && is_string($metadata['operationId']) && $metadata['operationId'] !== '') {
            $operationId = $metadata['operationId'];
            $this->usedOperationIds[$operationId] = true;

            return $operationId;
        }

        if ($operationAttributes instanceof ApiOperation && $operationAttributes->operationId !== null && $operationAttributes->operationId !== '') {
            $operationId = $operationAttributes->operationId;
            $this->usedOperationIds[$operationId] = true;

            return $operationId;
        }

        return $this->uniqueAutoOperationId($method, $path);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function resolveSummary(array $metadata, ?ApiOperation $operationAttributes): ?string
    {
        if (array_key_exists('summary', $metadata) && is_string($metadata['summary'])) {
            return $metadata['summary'];
        }

        if ($operationAttributes instanceof ApiOperation) {
            return $operationAttributes->summary;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function resolveDescription(array $metadata, ?ApiOperation $operationAttributes): ?string
    {
        if (array_key_exists('description', $metadata) && is_string($metadata['description'])) {
            return $metadata['description'];
        }

        if ($operationAttributes instanceof ApiOperation) {
            return $operationAttributes->description;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $metadata
     * @param list<object> $methodAttributes
     * @param list<object> $classAttributes
     * @return list<string>
     */
    private function resolveTags(
        array $metadata,
        ?ApiOperation $operationAttributes,
        array $methodAttributes,
        array $classAttributes,
    ): array {
        $tags = [];

        if (array_key_exists('tags', $metadata) && is_array($metadata['tags'])) {
            foreach ($metadata['tags'] as $tag) {
                if (is_string($tag) && $tag !== '') {
                    $tags[$tag] = true;
                }
            }
        } elseif ($operationAttributes instanceof ApiOperation && $operationAttributes->tags !== []) {
            foreach ($operationAttributes->tags as $tag) {
                if ($tag !== '') {
                    $tags[$tag] = true;
                }
            }
        } else {
            foreach ($methodAttributes as $attribute) {
                if ($attribute instanceof ApiTag && $attribute->name !== '') {
                    $tags[$attribute->name] = true;
                }
            }

            if ($tags === []) {
                foreach ($classAttributes as $attribute) {
                    if ($attribute instanceof ApiTag && $attribute->name !== '') {
                        $tags[$attribute->name] = true;
                    }
                }
            }
        }

        return array_keys($tags);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function resolveDeprecated(array $metadata, ?ApiOperation $operationAttributes): bool
    {
        if (array_key_exists('deprecated', $metadata) && is_bool($metadata['deprecated'])) {
            return $metadata['deprecated'];
        }

        if ($operationAttributes instanceof ApiOperation) {
            return $operationAttributes->deprecated;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $metadata
     * @param list<object> $methodAttributes
     * @param list<object> $classAttributes
     * @return array<array-key, mixed>|null
     */
    private function resolveSecurity(
        array $metadata,
        ?ApiOperation $operationAttributes,
        array $methodAttributes,
        array $classAttributes,
    ): ?array {
        if (array_key_exists('security', $metadata) && is_array($metadata['security'])) {
            return $metadata['security'];
        }

        if ($operationAttributes instanceof ApiOperation && $operationAttributes->security !== null) {
            return $operationAttributes->security;
        }

        $securityAttributes = [];

        foreach ($methodAttributes as $attribute) {
            if ($attribute instanceof ApiSecurity) {
                $securityAttributes[] = $attribute;
            }
        }

        if ($securityAttributes === []) {
            foreach ($classAttributes as $attribute) {
                if ($attribute instanceof ApiSecurity) {
                    $securityAttributes[] = $attribute;
                }
            }
        }

        if ($securityAttributes === []) {
            return null;
        }

        $security = [];

        foreach ($securityAttributes as $attribute) {
            $security[] = [$attribute->name => $attribute->scopes];
        }

        return $security;
    }

    /**
     * @param array<string, mixed>|null $requestBody
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>|null
     */
    private function applyRequestBodyMetadata(?array $requestBody, array $metadata): ?array
    {
        if (!array_key_exists('requestBody', $metadata) || !is_array($metadata['requestBody'])) {
            return $requestBody;
        }

        /** @var array<string, mixed> $rawRequestBody */
        $rawRequestBody = $metadata['requestBody'];

        return $rawRequestBody;
    }

    /**
     * @param array<array-key, array<string, mixed>> $responses
     * @param array<string, mixed> $metadata
     * @return array<array-key, array<string, mixed>>
     */
    private function applyResponseMetadata(array $responses, array $metadata): array
    {
        if (!array_key_exists('responses', $metadata) || !is_array($metadata['responses'])) {
            return $responses;
        }

        foreach ($metadata['responses'] as $status => $response) {
            if (is_array($response)) {
                /** @var array<string, mixed> $responseData */
                $responseData = $response;
                $responses[(string) $status] = $responseData;
            }
        }

        return $responses;
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function applyParameterMetadata(array $operation, array $metadata): array
    {
        if (!array_key_exists('parameters', $metadata) || !is_array($metadata['parameters'])) {
            return $operation;
        }

        /** @var list<array<string, mixed>> $current */
        $current = $operation['parameters'] ?? [];

        foreach ($metadata['parameters'] as $rawParameter) {
            if (is_array($rawParameter)) {
                /** @var array<string, mixed> $rawParameterData */
                $rawParameterData = $rawParameter;
                $current[] = $rawParameterData;
            }
        }

        if ($current !== []) {
            $operation['parameters'] = $current;
        }

        return $operation;
    }

    /**
     * @param list<object> $classAttributes
     * @param list<object> $methodAttributes
     * @return array<string, mixed>|null
     */
    private function buildRequestBody(
        array $classAttributes,
        array $methodAttributes,
        ?ReflectionParameter $bodyParam,
        ?ApiRequestBody $bodyParamAttribute,
        ?string $contextClass,
    ): ?array {
        $classRequestBody = $this->firstInstance($classAttributes, ApiRequestBody::class);
        $methodRequestBody = $this->firstInstance($methodAttributes, ApiRequestBody::class);

        $attribute = $bodyParamAttribute;

        if ($attribute === null && $methodRequestBody instanceof ApiRequestBody) {
            $attribute = $methodRequestBody;
        }

        if ($attribute === null && $classRequestBody instanceof ApiRequestBody) {
            $attribute = $classRequestBody;
        }

        if ($bodyParam === null && $attribute === null) {
            return null;
        }

        $schema = null;

        if ($attribute !== null && $attribute->schema !== null) {
            $schema = $attribute->schema;
        } elseif ($attribute !== null && $attribute->type !== null) {
            $schema = $this->schemas->schemaForTypeName($attribute->type);
        } elseif ($bodyParam !== null) {
            $type = $bodyParam->getType();

            if ($type !== null) {
                $schema = $this->schemas->schemaForTypeMetadata(
                    $this->typeMetadata($type),
                    null,
                    $contextClass,
                );
            }
        }

        if ($schema === null) {
            $schema = [];
        }

        $contentType = 'application/json';
        $required = true;
        $content = ['schema' => $schema];

        if ($attribute !== null) {
            $contentType = $attribute->contentType;
            $required = $attribute->required;

            if ($attribute->example !== null) {
                $content['example'] = $attribute->example;
            }
        }

        $requestBody = [
            'required' => $required,
            'content' => [
                $contentType => $content,
            ],
        ];

        if ($attribute !== null && $attribute->description !== null) {
            $requestBody['description'] = $attribute->description;
        }

        return $requestBody;
    }

    /**
     * @param list<object> $classAttributes
     * @param list<object> $methodAttributes
     * @return array<array-key, array<string, mixed>>
     */
    private function buildResponses(
        array $classAttributes,
        array $methodAttributes,
        ?ReflectionType $returnType,
        string $method,
        ?string $contextClass,
    ): array {
        /** @var array<array-key, array<string, mixed>> $explicit */
        $explicit = [];

        foreach ($classAttributes as $attribute) {
            if ($attribute instanceof ApiResponses) {
                foreach ($attribute->responses as $response) {
                    $explicit[(string) $response->status] = $this->responseFromAttribute($response);
                }
            } elseif ($attribute instanceof ApiResponse) {
                $explicit[(string) $attribute->status] = $this->responseFromAttribute($attribute);
            }
        }

        foreach ($methodAttributes as $attribute) {
            if ($attribute instanceof ApiResponses) {
                foreach ($attribute->responses as $response) {
                    $explicit[(string) $response->status] = $this->responseFromAttribute($response);
                }
            } elseif ($attribute instanceof ApiResponse) {
                $explicit[(string) $attribute->status] = $this->responseFromAttribute($attribute);
            }
        }

        if ($explicit !== []) {
            return $explicit;
        }

        if ($returnType === null || $this->isVoidType($returnType)) {
            return [
                '204' => [
                    'description' => 'No Content',
                ],
            ];
        }

        if ($this->isResponseType($returnType)) {
            return [
                '200' => [
                    'description' => 'OK',
                ],
            ];
        }

        $metadata = $this->typeMetadata($returnType);
        $schema = $this->schemas->schemaForTypeMetadata($metadata, null, $contextClass);
        $status = $method === 'POST' ? '201' : '200';

        return [
            $status => [
                'description' => $this->defaultDescription((int) $status),
                'content' => [
                    'application/json' => [
                        'schema' => $schema,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function responseFromAttribute(ApiResponse $attribute): array
    {
        $status = (string) $attribute->status;
        $description = $attribute->description !== '' ? $attribute->description : $this->defaultDescription($attribute->status);
        /** @var array<string, mixed> $response */
        $response = [
            'description' => $description,
        ];

        $type = $attribute->type;

        if ($type !== null && !in_array(strtolower($type), ['void', 'none', 'null'], true)) {
            $schema = $attribute->schema ?? $this->schemas->schemaForTypeName($type);
            $content = ['schema' => $schema];

            if ($attribute->example !== null) {
                $content['example'] = $attribute->example;
            }

            $response['content'] = [
                $attribute->contentType => $content,
            ];
        } elseif ($attribute->schema !== null) {
            $content = ['schema' => $attribute->schema];

            if ($attribute->example !== null) {
                $content['example'] = $attribute->example;
            }

            $response['content'] = [
                $attribute->contentType => $content,
            ];
        }

        if ($attribute->headers !== []) {
            $response['headers'] = $attribute->headers;
        }

        return $response;
    }

    private function defaultDescription(int|string $status): string
    {
        if (is_string($status)) {
            return $status === 'default' ? 'Default response' : ucfirst($status);
        }

        return match ($status) {
            200 => 'OK',
            201 => 'Created',
            202 => 'Accepted',
            204 => 'No Content',
            301 => 'Moved Permanently',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            default => 'Response',
        };
    }

    /**
     * @param list<string> $pathParams
     */
    private function parameterKey(ApiParam $attribute, array $pathParams): string
    {
        $in = $this->resolveParamLocation($attribute, $pathParams);

        return $in . ':' . $attribute->name;
    }

    /**
     * @param list<string> $pathParams
     */
    private function resolveParamLocation(ApiParam $attribute, array $pathParams): string
    {
        $in = $attribute->in ?? (in_array($attribute->name, $pathParams, true) ? 'path' : 'query');

        if (!in_array($in, ['path', 'query', 'header', 'cookie'], true)) {
            throw new InvalidArgumentException('Unsupported parameter location "' . $in . '" for parameter "' . $attribute->name . '"');
        }

        return $in;
    }

    /**
     * @return array<string, mixed>
     */
    private function parameterSchema(ApiParam $attribute, ?ReflectionParameter $parameter, ?string $contextClass): array
    {
        if ($attribute->schema !== null) {
            $schema = $attribute->schema;
        } elseif ($attribute->type !== null) {
            $schema = $this->schemas->schemaForTypeName($attribute->type);
        } elseif ($parameter !== null) {
            $type = $parameter->getType();

            if ($type !== null) {
                $schema = $this->schemas->schemaForTypeMetadata(
                    $this->typeMetadata($type),
                    null,
                    $contextClass ?? $this->parameterContext($parameter),
                );
            } else {
                $schema = ['type' => 'string'];
            }
        } else {
            $schema = ['type' => 'string'];
        }

        if ($attribute->format !== null) {
            $schema['format'] = $attribute->format;
        }

        if ($attribute->default !== null) {
            $schema['default'] = $attribute->default;
        }

        if ($attribute->example !== null) {
            $schema['example'] = $attribute->example;
        }

        if ($attribute->enum !== null) {
            $schema['enum'] = $attribute->enum;
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function pathParamSchema(?string $pattern): array
    {
        if ($pattern !== null && $this->isIntegerPattern($pattern)) {
            return ['type' => 'integer'];
        }

        if ($pattern !== null) {
            return ['type' => 'string', 'pattern' => $pattern];
        }

        return ['type' => 'string'];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function applyPathPatternSchema(array $schema, ?string $pattern, ?ReflectionType $type): array
    {
        if ($pattern === null || !$this->isIntegerPattern($pattern)) {
            return $schema;
        }

        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($typeName === null || in_array(strtolower($typeName), ['string'], true)) {
            unset($schema['format'], $schema['minLength'], $schema['maxLength'], $schema['pattern']);
            $schema['type'] = 'integer';
        }

        return $schema;
    }

    private function isIntegerPattern(string $pattern): bool
    {
        $normalized = str_replace(['\\\\', ' '], ['\\', ''], trim($pattern));

        return in_array($normalized, ['\\d+', '\\d*', '[0-9]+', '[0-9]*', '\\d{1,}', '[0-9]{1,}'], true);
    }

    private function uniqueAutoOperationId(string $method, string $path): string
    {
        $segments = explode('/', trim($path, '/'));
        $parts = [];

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            $clean = trim($segment, '{}');
            $clean = preg_replace('/[^A-Za-z0-9]+/', ' ', $clean) ?? $clean;

            foreach (explode(' ', $clean) as $word) {
                if ($word === '') {
                    continue;
                }

                $parts[] = ucfirst($word);
            }
        }

        $base = strtolower($method) . implode('', $parts);

        if ($base === strtolower($method)) {
            $base .= 'Root';
        }

        $candidate = $base;
        $index = 2;

        while (isset($this->usedOperationIds[$candidate])) {
            $candidate = $base . $index;
            $index++;
        }

        $this->usedOperationIds[$candidate] = true;

        return $candidate;
    }

    private function isRequestType(?ReflectionType $type): bool
    {
        foreach ($this->namedTypeNames($type) as $name) {
            if (is_a($name, RequestInterface::class, true) || is_a($name, ServerRequestInterface::class, true)) {
                return true;
            }
        }

        return false;
    }

    private function isResponseType(?ReflectionType $type): bool
    {
        foreach ($this->namedTypeNames($type) as $name) {
            if (is_a($name, ResponseInterface::class, true)) {
                return true;
            }
        }

        return false;
    }

    private function isVoidType(ReflectionType $type): bool
    {
        if (!$type instanceof ReflectionNamedType) {
            return false;
        }

        return in_array(strtolower($type->getName()), ['void', 'never', 'null'], true);
    }

    private function isDtoType(?ReflectionType $type): bool
    {
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return false;
        }

        $name = $type->getName();

        if (in_array(strtolower($name), ['self', 'parent', 'static'], true)) {
            return false;
        }

        if (!class_exists($name) && !interface_exists($name) && !enum_exists($name)) {
            return false;
        }

        if (enum_exists($name) || is_a($name, DateTimeInterface::class, true)) {
            return false;
        }

        if (is_a($name, RequestInterface::class, true) || is_a($name, ResponseInterface::class, true)) {
            return false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function namedTypeNames(?ReflectionType $type): array
    {
        if ($type === null) {
            return [];
        }

        if ($type instanceof ReflectionNamedType) {
            if ($type->isBuiltin()) {
                return [];
            }

            return [$type->getName()];
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            $names = [];

            foreach ($type->getTypes() as $member) {
                foreach ($this->namedTypeNames($member) as $name) {
                    $names[] = $name;
                }
            }

            return $names;
        }

        return [];
    }

    private function typeMetadata(ReflectionType $type): TypeMetadata
    {
        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();
            $lower = strtolower($name);
            $isBuiltin = $type->isBuiltin();

            if (in_array($lower, ['true', 'false', 'null', 'mixed', 'void', 'never'], true)) {
                $isBuiltin = true;
            } elseif (in_array($lower, ['self', 'parent', 'static'], true)) {
                $isBuiltin = false;
            }

            return new TypeMetadata('named', $name, $isBuiltin, $type->allowsNull());
        }

        if ($type instanceof ReflectionUnionType) {
            $members = [];

            foreach ($type->getTypes() as $member) {
                $members[] = $this->typeMetadata($member);
            }

            return new TypeMetadata('union', null, false, $type->allowsNull(), $members);
        }

        if ($type instanceof ReflectionIntersectionType) {
            $members = [];

            foreach ($type->getTypes() as $member) {
                $members[] = $this->typeMetadata($member);
            }

            return new TypeMetadata('intersection', null, false, $type->allowsNull(), $members);
        }

        throw new InvalidArgumentException('Unsupported reflection type');
    }

    private function parameterContext(ReflectionParameter $parameter): ?string
    {
        $declaringFunction = $parameter->getDeclaringFunction();

        if ($declaringFunction instanceof ReflectionMethod) {
            return $declaringFunction->getDeclaringClass()->getName();
        }

        return null;
    }

    private function resolveHandler(mixed $handler): ?ReflectionFunctionAbstract
    {
        if ($handler === null) {
            return null;
        }

        $key = self::handlerCacheKey($handler);

        if ($key !== null && isset($this->handlerReflectionCache[$key])) {
            return $this->handlerReflectionCache[$key];
        }

        $reflection = $this->resolveHandlerUncached($handler);

        if ($key !== null && $reflection !== null) {
            $this->handlerReflectionCache[$key] = $reflection;
        }

        return $reflection;
    }

    private static function handlerCacheKey(mixed $handler): ?string
    {
        if (is_string($handler)) {
            return 's:' . $handler;
        }

        if ($handler instanceof \Closure) {
            return 'cl:' . spl_object_id($handler);
        }

        if (is_array($handler) && count($handler) >= 2 && is_string($handler[1])) {
            $target = $handler[0];

            if (is_object($target)) {
                return 'o:' . spl_object_id($target) . ':' . $handler[1];
            }

            if (is_string($target)) {
                return 'c:' . $target . ':' . $handler[1];
            }
        }

        if (is_object($handler)) {
            return 'obj:' . spl_object_id($handler);
        }

        return null;
    }

    private function resolveHandlerUncached(mixed $handler): ?ReflectionFunctionAbstract
    {
        try {
            if ($handler instanceof \Closure) {
                return new ReflectionFunction($handler);
            }

            if (is_array($handler) && count($handler) >= 2 && is_string($handler[1])) {
                $target = $handler[0];

                if (is_object($target)) {
                    return new ReflectionMethod($target, $handler[1]);
                }

                if (is_string($target) && (class_exists($target) || interface_exists($target))) {
                    return new ReflectionMethod($target, $handler[1]);
                }

                return null;
            }

            if (is_string($handler)) {
                if (function_exists($handler)) {
                    return new ReflectionFunction($handler);
                }

                if (str_contains($handler, '::')) {
                    [$class, $method] = explode('::', $handler, 2);

                    if (class_exists($class) || interface_exists($class)) {
                        return new ReflectionMethod($class, $method);
                    }
                }

                return null;
            }

            if (is_object($handler)) {
                if (method_exists($handler, '__invoke')) {
                    return new ReflectionMethod($handler, '__invoke');
                }

                if (method_exists($handler, 'handle')) {
                    return new ReflectionMethod($handler, 'handle');
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param ReflectionClass<object>|ReflectionFunctionAbstract|ReflectionParameter $reflection
     * @return list<object>
     */
    private function attributesOf(ReflectionClass|ReflectionFunctionAbstract|ReflectionParameter $reflection): array
    {
        $key = self::reflectionCacheKey($reflection);

        if (isset($this->attributesCache[$key])) {
            return $this->attributesCache[$key];
        }

        $attributes = [];

        foreach ($reflection->getAttributes() as $attribute) {
            try {
                $attributes[] = $attribute->newInstance();
            } catch (Throwable) {
                // Invalid attribute is skipped; remaining attributes are still collected.
            }
        }

        $this->attributesCache[$key] = $attributes;

        return $attributes;
    }

    /**
     * @param ReflectionClass<object>|ReflectionFunctionAbstract|ReflectionParameter $reflection
     */
    private static function reflectionCacheKey(ReflectionClass|ReflectionFunctionAbstract|ReflectionParameter $reflection): string
    {
        if ($reflection instanceof ReflectionClass) {
            return 'c:' . $reflection->getName();
        }

        if ($reflection instanceof ReflectionParameter) {
            return self::reflectionCacheKey($reflection->getDeclaringFunction()) . '#p:' . $reflection->getPosition();
        }

        if ($reflection instanceof ReflectionMethod) {
            return 'm:' . $reflection->getDeclaringClass()->getName() . '::' . $reflection->getName();
        }

        if ($reflection instanceof ReflectionFunction && $reflection->isClosure()) {
            return 'cl:' . spl_object_id($reflection);
        }

        return 'f:' . $reflection->getName();
    }

    /**
     * @param ReflectionClass<object> $class
     * @return list<object>
     */
    private function classAttributes(ReflectionClass $class): array
    {
        $className = $class->getName();

        if (isset($this->classAttributesCache[$className])) {
            return $this->classAttributesCache[$className];
        }

        $attributes = [];
        $chain = [];
        $current = $class;

        while (true) {
            $chain[] = $current;
            $parent = $current->getParentClass();

            if ($parent === false) {
                break;
            }

            $current = $parent;
        }

        foreach (array_reverse($chain) as $classReflection) {
            foreach ($this->attributesOf($classReflection) as $attribute) {
                $attributes[] = $attribute;
            }
        }

        $this->classAttributesCache[$className] = $attributes;

        return $attributes;
    }

    /**
     * @template T of object
     * @param list<object> $attributes
     * @param class-string<T> $class
     * @return T|null
     */
    private function firstInstance(array $attributes, string $class): ?object
    {
        foreach ($attributes as $attribute) {
            if ($attribute instanceof $class) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * @param list<object> $attributes
     * @param class-string $class
     */
    private function hasAttributeInstance(array $attributes, string $class): bool
    {
        return $this->firstInstance($attributes, $class) !== null;
    }

    /**
     * @return array{ok: bool, value: mixed}
     */
    private function normalizeScalar(mixed $value): array
    {
        if (is_scalar($value) || $value === null) {
            return ['ok' => true, 'value' => $value];
        }

        if ($value instanceof \BackedEnum) {
            return ['ok' => true, 'value' => $value->value];
        }

        return ['ok' => false, 'value' => null];
    }
}
