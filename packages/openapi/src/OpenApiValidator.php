<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use WeakMap;

final class OpenApiValidator
{
    /** @var WeakMap<Document, ValidationResult>|null */
    private static ?WeakMap $documentCache = null;

    private const SCHEMA_TYPES = [
        'string' => true,
        'number' => true,
        'integer' => true,
        'boolean' => true,
        'array' => true,
        'object' => true,
        'null' => true,
    ];

    private const HTTP_METHODS = [
        'get' => true,
        'put' => true,
        'post' => true,
        'delete' => true,
        'options' => true,
        'head' => true,
        'patch' => true,
        'trace' => true,
    ];

    private const PATH_ITEM_KEYS = [
        'summary' => true,
        'description' => true,
        'servers' => true,
        'parameters' => true,
        '$ref' => true,
    ];

    private const PARAMETER_LOCATIONS = [
        'path' => true,
        'query' => true,
        'header' => true,
        'cookie' => true,
    ];

    private const SECURITY_SCHEME_TYPES = [
        'apiKey' => true,
        'http' => true,
        'oauth2' => true,
        'openIdConnect' => true,
    ];

    /**
     * @param Document|array<string, mixed> $document
     */
    public function validate(Document|array $document): ValidationResult
    {
        $documentCache = null;

        if ($document instanceof Document) {
            if (self::$documentCache === null) {
                self::$documentCache = new WeakMap();
            }

            $documentCache = self::$documentCache;
            $cached = $documentCache[$document] ?? null;

            if ($cached !== null) {
                return $cached;
            }
        }

        $data = $document instanceof Document ? $document->toArray() : $document;

        /** @var list<string> $errors */
        $errors = [];
        /** @var list<string> $warnings */
        $warnings = [];

        $version = $data['openapi'] ?? null;

        if (!is_string($version) || $version === '') {
            $errors[] = 'Missing "openapi" version';
        } elseif ($version !== '3.1.0') {
            $errors[] = 'Unsupported OpenAPI version "' . $version . '"; expected "3.1.0"';
        }

        $info = $data['info'] ?? null;

        if (!is_array($info)) {
            $errors[] = 'Missing "info" object';
        } else {
            $title = $info['title'] ?? null;

            if (!is_string($title) || trim($title) === '') {
                $errors[] = 'Missing or empty "info.title"';
            }

            $infoVersion = $info['version'] ?? null;

            if (!is_string($infoVersion) || trim($infoVersion) === '') {
                $errors[] = 'Missing or empty "info.version"';
            }
        }

        $paths = $data['paths'] ?? null;

        if (!is_array($paths)) {
            $errors[] = 'Missing "paths" object';
        } else {
            $this->validatePaths($data, $paths, $errors, $warnings);
        }

        $components = $data['components'] ?? null;

        if ($components !== null) {
            if (!is_array($components)) {
                $errors[] = '"components" must be an object';
            } else {
                $this->validateComponents($components, $errors, $warnings);
            }
        }

        $refs = [];
        $seenRefs = [];
        $this->collectRefs($data, $refs, $seenRefs);

        foreach ($refs as $ref) {
            if (!str_starts_with($ref, '#')) {
                $warnings[] = 'External $ref is not validated: ' . $ref;
                continue;
            }

            if ($this->resolvePointer($data, $ref) === null) {
                $errors[] = 'Unresolved $ref: ' . $ref;
            }
        }

        $result = new ValidationResult(array_values(array_unique($errors)), array_values(array_unique($warnings)));

        if ($documentCache !== null) {
            $documentCache[$document] = $result;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $document
     * @param array<array-key, mixed> $paths
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private function validatePaths(array $document, array $paths, array &$errors, array &$warnings): void
    {
        $operationIds = [];

        foreach ($paths as $path => $pathItem) {
            if (!is_string($path)) {
                $errors[] = 'Path key must be a string';
                continue;
            }

            if ($path === '' || $path[0] !== '/') {
                $errors[] = 'Path "' . $path . '" must start with "/"';
            }

            if (!is_array($pathItem)) {
                $errors[] = 'Path item "' . $path . '" must be an object';
                continue;
            }

            $templateParams = null;

            foreach ($pathItem as $method => $operation) {
                if (!is_string($method)) {
                    $errors[] = 'Operation key for path "' . $path . '" must be a string';
                    continue;
                }

                if (!isset(self::HTTP_METHODS[strtolower($method)])) {
                    if (!isset(self::PATH_ITEM_KEYS[$method])) {
                        $errors[] = 'Unsupported path item key "' . $method . '" for path "' . $path . '"';
                    }

                    continue;
                }

                if (!is_array($operation)) {
                    $errors[] = 'Operation "' . strtoupper($method) . ' ' . $path . '" must be an object';
                    continue;
                }

                $operationId = $operation['operationId'] ?? null;

                if ($operationId === null) {
                    $warnings[] = 'Operation "' . strtoupper($method) . ' ' . $path . '" has no operationId';
                } elseif (!is_string($operationId) || $operationId === '') {
                    $errors[] = 'Operation "' . strtoupper($method) . ' ' . $path . '" has an invalid operationId';
                } elseif (isset($operationIds[$operationId])) {
                    $errors[] = 'Duplicate operationId "' . $operationId . '"';
                } else {
                    $operationIds[$operationId] = true;
                }

                $responses = $operation['responses'] ?? null;

                if (!is_array($responses)) {
                    $errors[] = 'Operation "' . strtoupper($method) . ' ' . $path . '" is missing responses';
                } elseif ($responses === []) {
                    $errors[] = 'Operation "' . strtoupper($method) . ' ' . $path . '" must define at least one response';
                } else {
                    foreach ($responses as $status => $response) {
                        if (!is_array($response)) {
                            $errors[] = 'Response "' . (string) $status . '" of "' . strtoupper($method) . ' ' . $path . '" must be an object';
                            continue;
                        }

                        $description = $response['description'] ?? null;

                        if (!is_string($description) || $description === '') {
                            $errors[] = 'Response "' . (string) $status . '" of "' . strtoupper($method) . ' ' . $path . '" is missing description';
                        }
                    }
                }

                $parameters = $operation['parameters'] ?? [];

                if (!is_array($parameters)) {
                    $errors[] = 'Parameters of "' . strtoupper($method) . ' ' . $path . '" must be an array';
                } else {
                    $declaredPathParams = [];

                    foreach ($parameters as $parameter) {
                        if (!is_array($parameter)) {
                            $errors[] = 'Parameter of "' . strtoupper($method) . ' ' . $path . '" must be an object';
                            continue;
                        }

                        $name = $parameter['name'] ?? null;
                        $in = $parameter['in'] ?? null;

                        if (!is_string($name) || $name === '') {
                            $errors[] = 'Parameter of "' . strtoupper($method) . ' ' . $path . '" is missing name';
                        }

                        if (!is_string($in) || !isset(self::PARAMETER_LOCATIONS[$in])) {
                            $errors[] = 'Parameter "' . (string) $name . '" of "' . strtoupper($method) . ' ' . $path . '" has invalid location';
                        }

                        if ($in === 'path') {
                            if (is_string($name)) {
                                $declaredPathParams[$name] = true;
                            }

                            if (($parameter['required'] ?? false) !== true) {
                                $errors[] = 'Path parameter "' . (string) $name . '" must be required';
                            }
                        }
                    }

                    if ($templateParams === null) {
                        $templateParams = [];

                        if (preg_match_all('/\{([^}]+)\}/', $path, $matches) > 0) {
                            foreach ($matches[1] as $templateName) {
                                $colon = strpos($templateName, ':');
                                $templateParams[] = $colon === false ? $templateName : substr($templateName, 0, $colon);
                            }
                        }
                    }

                    foreach ($templateParams as $cleanName) {
                        if (!isset($declaredPathParams[$cleanName])) {
                            $errors[] = 'Path parameter "' . $cleanName . '" is not declared for "' . strtoupper($method) . ' ' . $path . '"';
                        }
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $components
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private function validateComponents(array $components, array &$errors, array &$warnings): void
    {
        $schemas = $components['schemas'] ?? null;

        if ($schemas !== null) {
            if (!is_array($schemas)) {
                $errors[] = '"components.schemas" must be an object';
            } else {
                foreach ($schemas as $name => $schema) {
                    if (!is_string($name) || $name === '') {
                        $errors[] = 'Component schema name must be a non-empty string';
                        continue;
                    }

                    if (!is_array($schema)) {
                        $errors[] = 'Component schema "' . $name . '" must be an object';
                        continue;
                    }

                    $this->validateSchema($schema, 'components.schemas.' . $name, $errors, $warnings);
                }
            }
        }

        $securitySchemes = $components['securitySchemes'] ?? null;

        if ($securitySchemes !== null) {
            if (!is_array($securitySchemes)) {
                $errors[] = '"components.securitySchemes" must be an object';
            } else {
                foreach ($securitySchemes as $name => $scheme) {
                    if (!is_array($scheme)) {
                        $errors[] = 'Security scheme "' . (string) $name . '" must be an object';
                        continue;
                    }

                    $type = $scheme['type'] ?? null;

                    if (!is_string($type) || !isset(self::SECURITY_SCHEME_TYPES[$type])) {
                        $errors[] = 'Security scheme "' . (string) $name . '" has invalid type';
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private function validateSchema(array $schema, string $path, array &$errors, array &$warnings): void
    {
        $type = $schema['type'] ?? null;

        if ($type !== null) {
            if (is_string($type)) {
                if (!isset(self::SCHEMA_TYPES[$type])) {
                    $errors[] = 'Schema "' . $path . '" has invalid type "' . $type . '"';
                }
            } elseif (is_array($type)) {
                foreach ($type as $item) {
                    if (!is_string($item) || !isset(self::SCHEMA_TYPES[$item])) {
                        $errors[] = 'Schema "' . $path . '" has invalid type entry';
                    }
                }
            } else {
                $errors[] = 'Schema "' . $path . '" has invalid type';
            }
        }

        $properties = $schema['properties'] ?? null;

        if ($properties !== null && !is_array($properties)) {
            $errors[] = 'Schema "' . $path . '" properties must be an object';
            $properties = null;
        }

        if (is_array($properties)) {
            foreach ($properties as $name => $propertySchema) {
                if (!is_array($propertySchema)) {
                    $errors[] = 'Property schema "' . $path . '.properties.' . (string) $name . '" must be an object';
                    continue;
                }

                $this->validateSchema($propertySchema, $path . '.properties.' . (string) $name, $errors, $warnings);
            }
        }

        $required = $schema['required'] ?? null;

        if ($required !== null) {
            if (!is_array($required)) {
                $errors[] = 'Schema "' . $path . '" required must be an array';
            } else {
                foreach ($required as $requiredName) {
                    if (!is_string($requiredName)) {
                        $errors[] = 'Schema "' . $path . '" required entries must be strings';
                        continue;
                    }

                    if (is_array($properties) && !array_key_exists($requiredName, $properties)) {
                        $errors[] = 'Schema "' . $path . '" marks undefined property "' . $requiredName . '" as required';
                    }
                }
            }
        }

        $items = $schema['items'] ?? null;

        if ($items !== null) {
            if (!is_array($items)) {
                $errors[] = 'Schema "' . $path . '" items must be an object';
            } else {
                $this->validateSchema($items, $path . '.items', $errors, $warnings);
            }
        }

        $additionalProperties = $schema['additionalProperties'] ?? null;

        if (is_array($additionalProperties)) {
            $this->validateSchema($additionalProperties, $path . '.additionalProperties', $errors, $warnings);
        }

        foreach (['oneOf', 'anyOf', 'allOf'] as $combinator) {
            $members = $schema[$combinator] ?? null;

            if ($members === null) {
                continue;
            }

            if (!is_array($members)) {
                $errors[] = 'Schema "' . $path . '" ' . $combinator . ' must be an array';
                continue;
            }

            foreach ($members as $index => $member) {
                if (!is_array($member)) {
                    $errors[] = 'Schema "' . $path . '" ' . $combinator . ' entry must be an object';
                    continue;
                }

                $this->validateSchema($member, $path . '.' . $combinator . '.' . (string) $index, $errors, $warnings);
            }
        }
    }

    /**
     * @param list<string> $refs
     * @param array<string, true> $seen
     */
    private function collectRefs(mixed $value, array &$refs, array &$seen): void
    {
        if (!is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if ($key === '$ref' && is_string($item)) {
                if (!isset($seen[$item])) {
                    $seen[$item] = true;
                    $refs[] = $item;
                }
                continue;
            }

            if (is_array($item)) {
                $this->collectRefs($item, $refs, $seen);
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @return array<array-key, mixed>|null
     */
    private function resolvePointer(array $document, string $ref): ?array
    {
        if (!str_starts_with($ref, '#/')) {
            return null;
        }

        if (str_starts_with($ref, '#/components/schemas/')) {
            $name = substr($ref, 21);

            if ($name !== '' && !str_contains($name, '/') && !str_contains($name, '~')) {
                $components = $document['components'] ?? null;

                if (is_array($components)) {
                    $schemas = $components['schemas'] ?? null;

                    if (is_array($schemas)) {
                        $schema = $schemas[$name] ?? null;

                        return is_array($schema) ? $schema : null;
                    }
                }

                return null;
            }
        }

        $segments = explode('/', substr($ref, 2));
        $current = $document;

        foreach ($segments as $segment) {
            $decoded = str_contains($segment, '~') ? str_replace(['~1', '~0'], ['/', '~'], $segment) : $segment;

            if (!is_array($current) || !array_key_exists($decoded, $current)) {
                return null;
            }

            $current = $current[$decoded];
        }

        return is_array($current) ? $current : null;
    }
}
