<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Internal\PathNormalizer;

/**
 * Adds Deprecation/Sunset/Link/Warning headers to responses for selected
 * endpoints (path patterns, HTTP methods and/or an arbitrary predicate such
 * as a route name attribute).
 */
final class DeprecationMiddleware implements MiddlewareInterface
{
    private readonly ApiDeprecation $deprecation;

    /** @var list<string> */
    private readonly array $paths;

    /** @var list<string> */
    private readonly array $methods;

    private readonly string $subject;

    /** @var (callable(ServerRequestInterface): bool)|null */
    private mixed $predicate = null;

    /**
     * @param ApiDeprecation|array<string, mixed> $deprecation
     * @param array<array-key, mixed> $paths Path patterns, "*" wildcard is supported
     * @param array<array-key, mixed> $methods Optional HTTP method restriction
     * @param (callable(ServerRequestInterface): bool)|null $predicate
     */
    public function __construct(
        ApiDeprecation|array $deprecation,
        array $paths = ['*'],
        array $methods = [],
        ?callable $predicate = null,
        string $subject = 'This API endpoint',
    ) {
        $this->deprecation = is_array($deprecation)
            ? ApiDeprecation::fromArray($deprecation)
            : $deprecation;

        $normalizedPaths = [];

        foreach ($paths as $path) {
            if (!is_string($path) || trim($path) === '') {
                throw new InvalidArgumentException('Deprecation middleware paths must be non-empty strings');
            }

            $normalizedPaths[] = $path;
        }

        if ($normalizedPaths === []) {
            throw new InvalidArgumentException('Deprecation middleware paths must not be empty');
        }

        $normalizedMethods = [];

        foreach ($methods as $method) {
            if (!is_string($method) || trim($method) === '') {
                throw new InvalidArgumentException('Deprecation middleware methods must be non-empty strings');
            }

            $normalizedMethods[] = strtoupper(trim($method));
        }

        if (trim($subject) === '' || preg_match('/[\x00-\x1F\x7F]/', $subject) === 1) {
            throw new InvalidArgumentException('Invalid deprecation subject');
        }

        $this->paths = $normalizedPaths;
        $this->methods = array_values(array_unique($normalizedMethods));
        $this->subject = $subject;
        $this->predicate = $predicate;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        if (!$this->matches($request)) {
            return $response;
        }

        return DeprecationHeaders::apply($response, $this->deprecation, $this->subject);
    }

    private function matches(ServerRequestInterface $request): bool
    {
        if ($this->methods !== []) {
            $method = strtoupper($request->getMethod());

            if (!in_array($method, $this->methods, true)) {
                return false;
            }
        }

        $path = PathNormalizer::normalize($request->getUri()->getPath());

        $pathMatched = false;

        foreach ($this->paths as $pattern) {
            if ($pattern === $path) {
                $pathMatched = true;
                break;
            }

            if (str_contains($pattern, '*')) {
                $regex = '~^' . str_replace('\\*', '.*', preg_quote($pattern, '~')) . '$~';

                if (preg_match($regex, $path) === 1) {
                    $pathMatched = true;
                    break;
                }
            }
        }

        if (!$pathMatched) {
            return false;
        }

        $predicate = $this->predicate;

        if ($predicate === null) {
            return true;
        }

        return (bool) $predicate($request);
    }
}
