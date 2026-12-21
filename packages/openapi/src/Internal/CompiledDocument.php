<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

/**
 * Compiled path/method lookup table for an OpenAPI document.
 *
 * @internal
 */
final class CompiledDocument
{
    private const array HTTP_METHODS = [
        'GET' => true,
        'PUT' => true,
        'POST' => true,
        'DELETE' => true,
        'OPTIONS' => true,
        'HEAD' => true,
        'PATCH' => true,
        'TRACE' => true,
    ];

    /**
     * @param array<string, mixed> $document
     * @param list<array{
     *     method: string,
     *     template: string,
     *     regex: string,
     *     params: list<string>,
     *     placeholders: int,
     *     pathItem: array<string, mixed>,
     *     operation: array<string, mixed>
     * }> $operations
     */
    private function __construct(
        private readonly array $document,
        private readonly array $operations,
    ) {
    }

    /**
     * @param array<string, mixed> $document
     */
    public static function fromArray(array $document): self
    {
        $paths = $document['paths'] ?? null;

        if (!is_array($paths)) {
            $paths = [];
        }

        $operations = [];

        foreach ($paths as $path => $pathItem) {
            if (!is_array($pathItem)) {
                continue;
            }

            $path = (string) $path;
            /** @var array<string, mixed> $pathItem */
            $pathItem = Reference::resolveArray($document, $pathItem);
            [$regex, $params] = self::compilePath($path);

            foreach ($pathItem as $method => $operation) {
                if (!is_array($operation)) {
                    continue;
                }

                $upper = strtoupper((string) $method);

                if (!isset(self::HTTP_METHODS[$upper])) {
                    continue;
                }

                /** @var array<string, mixed> $operation */
                $operations[] = [
                    'method' => $upper,
                    'template' => $path,
                    'regex' => $regex,
                    'params' => $params,
                    'placeholders' => count($params),
                    'pathItem' => $pathItem,
                    'operation' => $operation,
                ];
            }
        }

        usort(
            $operations,
            static function (array $left, array $right): int {
                return [$left['placeholders'], -strlen($left['template']), $left['template'], $left['method']]
                    <=> [$right['placeholders'], -strlen($right['template']), $right['template'], $right['method']];
            },
        );

        return new self($document, $operations);
    }

    /**
     * @return array<string, mixed>
     */
    public function document(): array
    {
        return $this->document;
    }

    /**
     * @return array{
     *     method: string,
     *     template: string,
     *     pathItem: array<string, mixed>,
     *     operation: array<string, mixed>,
     *     pathParams: array<string, string>
     * }|null
     */
    public function find(string $method, string $path): ?array
    {
        $upper = strtoupper($method);
        $match = $this->findExact($upper, $path);

        if ($match === null && $upper === 'HEAD') {
            $match = $this->findExact('GET', $path);
        }

        return $match;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    public function resolve(array $node): array
    {
        return Reference::resolveArray($this->document, $node);
    }

    /**
     * @return array{
     *     method: string,
     *     template: string,
     *     pathItem: array<string, mixed>,
     *     operation: array<string, mixed>,
     *     pathParams: array<string, string>
     * }|null
     */
    private function findExact(string $method, string $path): ?array
    {
        foreach ($this->operations as $entry) {
            if ($entry['method'] !== $method) {
                continue;
            }

            $matches = [];

            if (preg_match($entry['regex'], $path, $matches) !== 1) {
                continue;
            }

            $pathParams = [];

            foreach ($entry['params'] as $index => $name) {
                $pathParams[$name] = rawurldecode($matches[$index + 1] ?? '');
            }

            return [
                'method' => $entry['method'],
                'template' => $entry['template'],
                'pathItem' => $entry['pathItem'],
                'operation' => $entry['operation'],
                'pathParams' => $pathParams,
            ];
        }

        return null;
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private static function compilePath(string $path): array
    {
        $params = [];
        $regex = '';
        $offset = 0;

        if (preg_match_all('/\{([^{}]+)\}/', $path, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as $index => $whole) {
                $token = (string) $whole[0];
                $position = (int) $whole[1];
                $nameMatch = $matches[1][$index] ?? null;
                $name = is_array($nameMatch) ? (string) $nameMatch[0] : '';

                $regex .= preg_quote(substr($path, $offset, $position - $offset), '~');
                $regex .= '([^/]+)';
                $params[] = $name;
                $offset = $position + strlen($token);
            }
        }

        $regex .= preg_quote(substr($path, $offset), '~');

        if ($regex === '') {
            $regex = '/';
        }

        return ['~^' . $regex . '$~u', $params];
    }
}
