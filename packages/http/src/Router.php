<?php

declare(strict_types=1);

namespace Renesans\Http;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Internal\CallableHandler;
use Renesans\Http\Internal\ResponseResolver;
use Renesans\Http\Message\Response;

final class Router implements RequestHandlerInterface
{
    /**
     * @var list<array{method: string, path: string, handler: callable|RequestHandlerInterface, regex: string, params: list<string>, order: int}>
     */
    private array $routes = [];

    /**
     * @var array<string, array{static: array<string, array{method: string, path: string, handler: callable|RequestHandlerInterface, regex: string, params: list<string>, order: int}>, dynamic: list<array{method: string, path: string, handler: callable|RequestHandlerInterface, regex: string, params: list<string>, order: int}>}>
     */
    private array $methodIndexes = [];

    private int $nextOrder = 0;

    private readonly RequestHandlerInterface $notFoundHandler;

    public function __construct(RequestHandlerInterface|callable|null $notFoundHandler = null)
    {
        $this->notFoundHandler = match (true) {
            $notFoundHandler instanceof RequestHandlerInterface => $notFoundHandler,
            $notFoundHandler === null => new CallableHandler(
                static fn (): ResponseInterface => new Response(404, ['Content-Type' => 'text/plain'], 'Not Found'),
            ),
            default => new CallableHandler($notFoundHandler),
        };
    }

    public function addRoute(string $method, string $path, callable|RequestHandlerInterface $handler): self
    {
        $normalizedMethod = \strtoupper(\trim($method));

        if ($normalizedMethod === '') {
            throw new InvalidArgumentException('Route method must not be empty');
        }

        if ($normalizedMethod === 'ANY') {
            $normalizedMethod = '*';
        }

        [$regex, $params] = self::compilePath($path);

        $this->routes[] = [
            'method' => $normalizedMethod,
            'path' => $path,
            'handler' => $handler,
            'regex' => $regex,
            'params' => $params,
            'order' => $this->nextOrder++,
        ];
        $this->methodIndexes = [];

        return $this;
    }

    public function get(string $path, callable|RequestHandlerInterface $handler): self
    {
        return $this->addRoute('GET', $path, $handler);
    }

    public function post(string $path, callable|RequestHandlerInterface $handler): self
    {
        return $this->addRoute('POST', $path, $handler);
    }

    public function put(string $path, callable|RequestHandlerInterface $handler): self
    {
        return $this->addRoute('PUT', $path, $handler);
    }

    public function patch(string $path, callable|RequestHandlerInterface $handler): self
    {
        return $this->addRoute('PATCH', $path, $handler);
    }

    public function delete(string $path, callable|RequestHandlerInterface $handler): self
    {
        return $this->addRoute('DELETE', $path, $handler);
    }

    public function options(string $path, callable|RequestHandlerInterface $handler): self
    {
        return $this->addRoute('OPTIONS', $path, $handler);
    }

    public function head(string $path, callable|RequestHandlerInterface $handler): self
    {
        return $this->addRoute('HEAD', $path, $handler);
    }

    public function any(string $path, callable|RequestHandlerInterface $handler): self
    {
        return $this->addRoute('*', $path, $handler);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $rawMethod = $request->getMethod();
        $method = $rawMethod === 'GET' ? 'GET' : \strtoupper($rawMethod);
        $path = $request->getUri()->getPath();

        if ($path === '') {
            $path = '/';
        }

        $matches = [];
        $route = $this->findRoute($method, $path, $matches);

        if ($route === null && $method === 'HEAD') {
            $route = $this->findRoute('GET', $path, $matches);
        }

        if ($route !== null) {
            $params = [];

            if ($route['params'] !== []) {
                foreach ($route['params'] as $name) {
                    $params[$name] = \rawurldecode($matches[$name] ?? '');
                }
            }

            $attributes = ['_route' => $route['path'], '_route_params' => $params];

            if ($params !== []) {
                foreach ($params as $name => $value) {
                    $attributes[$name] = $value;
                }
            }

            if ($request instanceof \Renesans\Http\Message\ServerRequest) {
                $request = $request->withAddedAttributes($attributes);
            } else {
                foreach ($attributes as $name => $value) {
                    $request = $request->withAttribute($name, $value);
                }
            }

            $handler = $route['handler'];

            if ($handler instanceof RequestHandlerInterface) {
                return $handler->handle($request);
            }

            return ResponseResolver::resolve($handler($request));
        }

        $allowed = $this->allowedMethods($path);

        if ($allowed !== []) {
            return new Response(
                405,
                ['Allow' => \implode(', ', $allowed), 'Content-Type' => 'text/plain'],
                'Method Not Allowed',
            );
        }

        return $this->notFoundHandler->handle($request);
    }

    /**
     * @param array<int|string, string> $matches
     * @return array{method: string, path: string, handler: callable|RequestHandlerInterface, regex: string, params: list<string>, order: int}|null
     */
    private function findRoute(string $method, string $path, array &$matches): ?array
    {
        $index = $this->methodIndexes[$method] ?? null;

        if ($index === null) {
            $staticRoutes = [];
            $dynamicRoutes = [];

            foreach ($this->routes as $route) {
                if ($route['method'] !== $method && $route['method'] !== '*') {
                    continue;
                }

                if ($route['params'] === []) {
                    if (!isset($staticRoutes[$route['path']])) {
                        $staticRoutes[$route['path']] = $route;
                    }
                } else {
                    $dynamicRoutes[] = $route;
                }
            }

            $index = ['static' => $staticRoutes, 'dynamic' => $dynamicRoutes];
            $this->methodIndexes[$method] = $index;
        }

        $staticRoute = $index['static'][$path] ?? null;
        $staticOrder = $staticRoute !== null ? $staticRoute['order'] : \PHP_INT_MAX;

        foreach ($index['dynamic'] as $dynamicRoute) {
            if ($dynamicRoute['order'] >= $staticOrder) {
                break;
            }

            $dynamicMatches = [];

            if (\preg_match($dynamicRoute['regex'], $path, $dynamicMatches) === 1) {
                $matches = $dynamicMatches;

                return $dynamicRoute;
            }
        }

        return $staticRoute;
    }

    /**
     * @return list<string>
     */
    private function allowedMethods(string $path): array
    {
        $allowed = [];

        foreach ($this->routes as $route) {
            if (\preg_match($route['regex'], $path) !== 1) {
                continue;
            }

            if ($route['method'] === '*') {
                continue;
            }

            if (!\in_array($route['method'], $allowed, true)) {
                $allowed[] = $route['method'];
            }

            if ($route['method'] === 'GET' && !\in_array('HEAD', $allowed, true)) {
                $allowed[] = 'HEAD';
            }
        }

        return $allowed;
    }

    /**
     * @return array{string, list<string>}
     */
    private static function compilePath(string $path): array
    {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('Route path must start with "/"');
        }

        $regex = '^';
        $params = [];
        $length = \strlen($path);
        $index = 0;

        while ($index < $length) {
            if ($path[$index] === '{') {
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

                        if ($depth === 0) {
                            break;
                        }
                    }

                    $cursor++;
                }

                if ($depth !== 0) {
                    throw new InvalidArgumentException('Unclosed route parameter in path: ' . $path);
                }

                $inner = \substr($path, $index + 1, $cursor - $index - 1);
                $colon = \strpos($inner, ':');

                if ($colon === false) {
                    $name = $inner;
                    $pattern = '[^/]+';
                } else {
                    $name = \substr($inner, 0, $colon);
                    $pattern = \substr($inner, $colon + 1);
                }

                if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1) {
                    throw new InvalidArgumentException('Invalid route parameter name: ' . $name);
                }

                if (\in_array($name, $params, true)) {
                    throw new InvalidArgumentException('Duplicate route parameter name: ' . $name);
                }

                if ($pattern === '') {
                    $pattern = '[^/]+';
                }

                $params[] = $name;
                $regex .= '(?P<' . $name . '>' . self::escapeDelimiter($pattern) . ')';
                $index = $cursor + 1;

                continue;
            }

            $next = \strpos($path, '{', $index);
            $chunk = $next === false
                ? \substr($path, $index)
                : \substr($path, $index, $next - $index);
            $regex .= \preg_quote($chunk, '~');
            $index = $next === false ? $length : $next;
        }

        $regex = '~' . $regex . '$~D';

        if (@\preg_match($regex, '') === false) {
            throw new InvalidArgumentException('Invalid route pattern: ' . $path);
        }

        return [$regex, $params];
    }

    private static function escapeDelimiter(string $pattern): string
    {
        return (string) \preg_replace('/(?<!\\\\)~/', '\\~', $pattern);
    }
}
