<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\OpenApi\Validation\RequestValidationResult;

final readonly class OpenApiValidationOptions
{
    public const string MODE_ENFORCE = 'enforce';

    public const string MODE_LOG = 'log';

    public string $mode;

    /** @var list<string> */
    public array $ignorePaths;

    /** @var list<string> */
    public array $ignoreMethods;

    /** @var (Closure(RequestValidationResult, ServerRequestInterface): ResponseInterface)|null */
    public ?Closure $failureHandler;

    /**
     * @param array<array-key, mixed> $ignorePaths
     * @param array<array-key, mixed> $ignoreMethods
     * @param (callable(RequestValidationResult, ServerRequestInterface): ResponseInterface)|null $failureHandler
     */
    public function __construct(
        string $mode = self::MODE_ENFORCE,
        public bool $validateResponse = false,
        array $ignorePaths = [],
        array $ignoreMethods = [],
        public int $statusCode = 400,
        ?callable $failureHandler = null,
        public ?string $compiledCacheDirectory = null,
        public bool $allowUndocumentedRoutes = false,
    ) {
        $normalizedMode = strtolower(trim($mode));

        if (!in_array($normalizedMode, [self::MODE_ENFORCE, self::MODE_LOG], true)) {
            throw new InvalidArgumentException(
                'OpenAPI validation mode must be "' . self::MODE_ENFORCE . '" or "' . self::MODE_LOG . '"',
            );
        }

        if ($statusCode < 400 || $statusCode > 599) {
            throw new InvalidArgumentException('OpenAPI validation failure status must be between 400 and 599');
        }

        $paths = [];

        foreach ($ignorePaths as $path) {
            if (!is_string($path) || trim($path) === '') {
                throw new InvalidArgumentException('OpenAPI ignorePaths entries must be non-empty strings');
            }

            $paths[] = $path;
        }

        $methods = [];

        foreach ($ignoreMethods as $method) {
            if (!is_string($method) || trim($method) === '') {
                throw new InvalidArgumentException('OpenAPI ignoreMethods entries must be non-empty strings');
            }

            $methods[] = strtoupper(trim($method));
        }

        $this->mode = $normalizedMode;
        $this->ignorePaths = $paths;
        $this->ignoreMethods = array_values(array_unique($methods));
        $this->failureHandler = $failureHandler !== null ? Closure::fromCallable($failureHandler) : null;
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        $mapping = [
            'mode' => 'mode',
            'validateResponse' => 'validateResponse',
            'validate_response' => 'validateResponse',
            'ignorePaths' => 'ignorePaths',
            'ignore_paths' => 'ignorePaths',
            'ignoreMethods' => 'ignoreMethods',
            'ignore_methods' => 'ignoreMethods',
            'statusCode' => 'statusCode',
            'status_code' => 'statusCode',
            'failureHandler' => 'failureHandler',
            'failure_handler' => 'failureHandler',
            'compiledCacheDirectory' => 'compiledCacheDirectory',
            'compiled_cache_directory' => 'compiledCacheDirectory',
            'allowUndocumentedRoutes' => 'allowUndocumentedRoutes',
            'allow_undocumented_routes' => 'allowUndocumentedRoutes',
        ];

        $values = [];

        foreach ($options as $key => $value) {
            if (!is_string($key) || !isset($mapping[$key])) {
                throw new InvalidArgumentException('Unknown OpenAPI validation option: ' . (string) $key);
            }

            $values[$mapping[$key]] = $value;
        }

        $mode = $values['mode'] ?? self::MODE_ENFORCE;
        $validateResponse = $values['validateResponse'] ?? false;
        $ignorePaths = $values['ignorePaths'] ?? [];
        $ignoreMethods = $values['ignoreMethods'] ?? [];
        $statusCode = $values['statusCode'] ?? 400;
        $failureHandler = $values['failureHandler'] ?? null;
        $cacheDirectory = $values['compiledCacheDirectory'] ?? null;
        $allowUndocumentedRoutes = $values['allowUndocumentedRoutes'] ?? false;

        if (!is_string($mode) || !is_bool($validateResponse) || !is_int($statusCode) || !is_bool($allowUndocumentedRoutes)) {
            throw new InvalidArgumentException('Invalid OpenAPI validation mode/validateResponse/statusCode option');
        }

        if (!is_array($ignorePaths) || !is_array($ignoreMethods)) {
            throw new InvalidArgumentException('OpenAPI ignorePaths/ignoreMethods options must be arrays');
        }

        if ($failureHandler !== null && !is_callable($failureHandler)) {
            throw new InvalidArgumentException('OpenAPI failureHandler option must be callable');
        }

        if ($cacheDirectory !== null && !is_string($cacheDirectory)) {
            throw new InvalidArgumentException('OpenAPI compiledCacheDirectory option must be a string or null');
        }

        /** @var list<string> $paths */
        $paths = array_values($ignorePaths);
        /** @var list<string> $methods */
        $methods = array_values($ignoreMethods);

        /** @var (callable(RequestValidationResult, ServerRequestInterface): ResponseInterface)|null $handler */
        $handler = $failureHandler;

        return new self(
            mode: $mode,
            validateResponse: $validateResponse,
            ignorePaths: $paths,
            ignoreMethods: $methods,
            statusCode: $statusCode,
            failureHandler: $handler,
            compiledCacheDirectory: $cacheDirectory,
            allowUndocumentedRoutes: $allowUndocumentedRoutes,
        );
    }
}
