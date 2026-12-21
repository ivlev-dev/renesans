<?php

declare(strict_types=1);

namespace Renesans\Http;

use InvalidArgumentException;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Coroutine\Future;
use Renesans\Http\Exception\MethodNotAllowedException as PublicMethodNotAllowedException;
use Renesans\Http\Exception\NotFoundException as PublicNotFoundException;
use Renesans\Http\Internal\CallableHandler;
use Renesans\Http\Internal\CallableMiddleware;
use Renesans\Http\Internal\MiddlewareHandler;
use Renesans\Http\Internal\RequestContext;
use Renesans\Http\Message\Response;
use Renesans\Http\Routing\ArgumentResolver;
use Renesans\Http\Routing\ControllerResolver;
use Renesans\Http\Routing\Exception\RouteNotFoundException;
use Renesans\Http\Routing\ServiceResolverInterface;
use Renesans\Http\Serialization\ContentNegotiator;
use Throwable;

use function Renesans\Coroutine\await;

final class Router implements RequestHandlerInterface
{
    /**
     * @var list<array{
     *     method: string,
     *     path: string,
     *     handler: callable|array<array-key, mixed>|RequestHandlerInterface,
     *     regex: string,
     *     params: list<string>,
     *     order: int,
     *     name: string|null,
     *     namePrefix: string,
     *     middleware: list<MiddlewareInterface|callable>
     * }>
     */
    private array $routes = [];

    /**
     * @var array<string, array{static: array<string, array{method: string, path: string, handler: callable|array<array-key, mixed>|RequestHandlerInterface, regex: string, params: list<string>, order: int, name: string|null, namePrefix: string, middleware: list<MiddlewareInterface|callable>}>, dynamic: list<array{method: string, path: string, handler: callable|array<array-key, mixed>|RequestHandlerInterface, regex: string, params: list<string>, order: int, name: string|null, namePrefix: string, middleware: list<MiddlewareInterface|callable>}>}>
     */
    private array $methodIndexes = [];

    /** @var array<string, int> */
    private array $namedRoutes = [];

    /**
     * @var list<array{prefix: string, namePrefix: string, middleware: list<MiddlewareInterface|callable>}>
     */
    private array $groupStack = [];

    private int $nextOrder = 0;

    /** @var RequestHandlerInterface|callable */
    private mixed $notFoundHandler;

    /** @var RequestHandlerInterface|callable|null */
    private mixed $methodNotAllowedHandler = null;

    private ControllerResolver $controllerResolver;

    private ArgumentResolver $argumentResolver;

    private ContentNegotiator $contentNegotiator;

    private bool $throwHttpExceptions = false;

    /**
     * Compiled per-route pipeline cache keyed by route order.
     *
     * @var array<int, RequestHandlerInterface>
     */
    private array $routePipelines = [];

    public function __construct(
        RequestHandlerInterface|callable|null $notFoundHandler = null,
        ?ControllerResolver $controllerResolver = null,
        ?ArgumentResolver $argumentResolver = null,
        ?ContentNegotiator $contentNegotiator = null,
    ) {
        $this->notFoundHandler = $notFoundHandler ?? static fn (): ResponseInterface => new Response(
            404,
            ['Content-Type' => 'text/plain'],
            'Not Found',
        );
        $this->controllerResolver = $controllerResolver ?? new ControllerResolver();
        $this->argumentResolver = $argumentResolver ?? new ArgumentResolver();
        $this->contentNegotiator = $contentNegotiator ?? new ContentNegotiator();
    }

    public function setControllerResolver(ControllerResolver $resolver): self
    {
        $this->controllerResolver = $resolver;

        return $this;
    }

    public function getControllerResolver(): ControllerResolver
    {
        return $this->controllerResolver;
    }

    public function setArgumentResolver(ArgumentResolver $resolver): self
    {
        $this->argumentResolver = $resolver;

        return $this;
    }

    public function getArgumentResolver(): ArgumentResolver
    {
        return $this->argumentResolver;
    }

    public function setContentNegotiator(ContentNegotiator $negotiator): self
    {
        $this->contentNegotiator = $negotiator;

        return $this;
    }

    public function getContentNegotiator(): ContentNegotiator
    {
        return $this->contentNegotiator;
    }

    public function setServiceResolver(?ServiceResolverInterface $resolver): self
    {
        $this->controllerResolver->setServiceResolver($resolver);
        $this->argumentResolver->setServiceResolver($resolver);

        return $this;
    }

    public function getServiceResolver(): ?ServiceResolverInterface
    {
        return $this->argumentResolver->getServiceResolver();
    }

    public function setBodyMapper(mixed $bodyMapper): self
    {
        $this->argumentResolver->setBodyMapper($bodyMapper);

        return $this;
    }

    public function setValidator(mixed $validator): self
    {
        $this->argumentResolver->setValidator($validator);

        return $this;
    }

    public function throwHttpExceptions(bool $enabled = true): self
    {
        $this->throwHttpExceptions = $enabled;

        return $this;
    }

    public function setNotFoundHandler(RequestHandlerInterface|callable $handler): self
    {
        $this->notFoundHandler = $handler;

        return $this;
    }

    public function setMethodNotAllowedHandler(RequestHandlerInterface|callable|null $handler): self
    {
        $this->methodNotAllowedHandler = $handler;

        return $this;
    }

    /**
     * Registers a group of routes with a shared prefix, middleware and name prefix.
     * The third argument accepts either middleware (single/list) or an options array
     * with keys "middleware", "name"/"namePrefix"/"as".
     *
     * @param callable(Router): mixed $routes
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function group(
        string $prefix,
        callable $routes,
        MiddlewareInterface|callable|array $middleware = [],
        string $namePrefix = '',
    ): self {
        $normalizedPrefix = \trim($prefix);

        if ($normalizedPrefix === '/' || $normalizedPrefix === '') {
            $normalizedPrefix = '';
        } else {
            if ($normalizedPrefix[0] !== '/') {
                throw new InvalidArgumentException('Group prefix must start with "/"');
            }

            $normalizedPrefix = \rtrim($normalizedPrefix, '/');
        }

        $groupMiddleware = [];

        if (\is_array($middleware)) {
            if (self::isOptionsArray($middleware)) {
                $options = $middleware;

                if (\array_key_exists('middleware', $options)) {
                    $groupMiddleware = self::normalizeMiddlewareList($options['middleware']);
                }

                if ($namePrefix === '') {
                    $name = $options['namePrefix'] ?? $options['name'] ?? $options['as'] ?? '';
                    $namePrefix = \is_string($name) ? $name : '';
                }
            } else {
                $groupMiddleware = self::normalizeMiddlewareList($middleware);
            }
        } elseif ($middleware !== null) {
            $groupMiddleware = self::normalizeMiddlewareList([$middleware]);
        }

        if (\is_array($middleware) && self::isOptionsArray($middleware)) {
            $allowed = ['middleware', 'name', 'namePrefix', 'as'];

            foreach ($middleware as $key => $_) {
                if (!\is_string($key) || !\in_array($key, $allowed, true)) {
                    throw new InvalidArgumentException('Unknown route group option: ' . (string) $key);
                }
            }
        }

        $this->groupStack[] = [
            'prefix' => $normalizedPrefix,
            'namePrefix' => $namePrefix,
            'middleware' => $groupMiddleware,
        ];

        try {
            $routes($this);
        } finally {
            \array_pop($this->groupStack);
        }

        return $this;
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function addRoute(
        string $method,
        string $path,
        callable|array|RequestHandlerInterface $handler,
        MiddlewareInterface|callable|array $middleware = [],
    ): self {
        $normalizedMethod = \strtoupper(\trim($method));

        if ($normalizedMethod === '') {
            throw new InvalidArgumentException('Route method must not be empty');
        }

        if ($normalizedMethod === 'ANY') {
            $normalizedMethod = '*';
        }

        if (\is_array($handler)) {
            self::validateControllerArray($handler);
        }

        $effectivePath = $this->applyGroupPrefix($path);
        [$regex, $params] = self::compilePath($effectivePath);

        $groupNamePrefix = '';
        $routeMiddleware = [];

        foreach ($this->groupStack as $group) {
            $groupNamePrefix .= $group['namePrefix'];

            foreach ($group['middleware'] as $item) {
                $routeMiddleware[] = $item;
            }
        }

        foreach (self::normalizeMiddlewareList($middleware) as $item) {
            $routeMiddleware[] = $item;
        }

        $this->routes[] = [
            'method' => $normalizedMethod,
            'path' => $effectivePath,
            'handler' => $handler,
            'regex' => $regex,
            'params' => $params,
            'order' => $this->nextOrder++,
            'name' => null,
            'namePrefix' => $groupNamePrefix,
            'middleware' => $routeMiddleware,
        ];
        $this->methodIndexes = [];

        return $this;
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function get(string $path, callable|array|RequestHandlerInterface $handler, MiddlewareInterface|callable|array $middleware = []): self
    {
        return $this->addRoute('GET', $path, $handler, $middleware);
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function post(string $path, callable|array|RequestHandlerInterface $handler, MiddlewareInterface|callable|array $middleware = []): self
    {
        return $this->addRoute('POST', $path, $handler, $middleware);
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function put(string $path, callable|array|RequestHandlerInterface $handler, MiddlewareInterface|callable|array $middleware = []): self
    {
        return $this->addRoute('PUT', $path, $handler, $middleware);
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function patch(string $path, callable|array|RequestHandlerInterface $handler, MiddlewareInterface|callable|array $middleware = []): self
    {
        return $this->addRoute('PATCH', $path, $handler, $middleware);
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function delete(string $path, callable|array|RequestHandlerInterface $handler, MiddlewareInterface|callable|array $middleware = []): self
    {
        return $this->addRoute('DELETE', $path, $handler, $middleware);
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function options(string $path, callable|array|RequestHandlerInterface $handler, MiddlewareInterface|callable|array $middleware = []): self
    {
        return $this->addRoute('OPTIONS', $path, $handler, $middleware);
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function head(string $path, callable|array|RequestHandlerInterface $handler, MiddlewareInterface|callable|array $middleware = []): self
    {
        return $this->addRoute('HEAD', $path, $handler, $middleware);
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     * @param MiddlewareInterface|callable|array<array-key, mixed> $middleware
     */
    public function any(string $path, callable|array|RequestHandlerInterface $handler, MiddlewareInterface|callable|array $middleware = []): self
    {
        return $this->addRoute('*', $path, $handler, $middleware);
    }

    public function name(string $name): self
    {
        $index = \count($this->routes) - 1;

        if ($index < 0) {
            throw new LogicException('Cannot name a route before any route is registered');
        }

        $normalized = \trim($name);

        if ($normalized === '') {
            throw new InvalidArgumentException('Route name must not be empty');
        }

        $route = $this->routes[$index];
        $fullName = $route['namePrefix'] . $normalized;

        if ($route['name'] !== null && $route['name'] !== $fullName) {
            throw new InvalidArgumentException(\sprintf('Route is already named "%s"', $route['name']));
        }

        if (isset($this->namedRoutes[$fullName]) && $this->namedRoutes[$fullName] !== $index) {
            throw new InvalidArgumentException(\sprintf('Duplicate route name "%s"', $fullName));
        }

        $this->routes[$index]['name'] = $fullName;
        $this->namedRoutes[$fullName] = $index;

        return $this;
    }

    /**
     * @param MiddlewareInterface|callable|array<array-key, mixed> ...$middleware
     */
    public function middleware(MiddlewareInterface|callable|array ...$middleware): self
    {
        $index = \count($this->routes) - 1;

        if ($index < 0) {
            throw new LogicException('Cannot attach middleware before any route is registered');
        }

        foreach (self::normalizeMiddlewareList($middleware) as $item) {
            $this->routes[$index]['middleware'][] = $item;
        }

        return $this;
    }

    public function routeExists(string $name): bool
    {
        return isset($this->namedRoutes[$name]);
    }

    /**
     * Generates a URL path for a named route, substituting route parameters and
     * appending any remaining parameters (plus explicit $query) as query string.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $query
     */
    public function route(string $name, array $parameters = [], array $query = []): string
    {
        $index = $this->namedRoutes[$name] ?? null;

        if ($index === null || !isset($this->routes[$index])) {
            throw RouteNotFoundException::forName($name);
        }

        $route = $this->routes[$index];
        $values = [];
        $remaining = $parameters;

        foreach ($route['params'] as $paramName) {
            if (!\array_key_exists($paramName, $parameters)) {
                throw new InvalidArgumentException(\sprintf(
                    'Missing required parameter "%s" for route "%s"',
                    $paramName,
                    $name,
                ));
            }

            $value = $parameters[$paramName];

            if (!\is_scalar($value) && !$value instanceof \Stringable) {
                throw new InvalidArgumentException(\sprintf(
                    'Route parameter "%s" must be scalar or Stringable',
                    $paramName,
                ));
            }

            $values[$paramName] = \rawurlencode((string) $value);
            unset($remaining[$paramName]);
        }

        $path = self::substitutePath($route['path'], $values);
        $queryParameters = \array_merge($remaining, $query);

        if ($queryParameters === []) {
            return $path;
        }

        $queryString = \http_build_query($queryParameters, '', '&', \PHP_QUERY_RFC3986);

        return $queryString === '' ? $path : $path . '?' . $queryString;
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

            try {
                if ($route['middleware'] === [] && $handler instanceof RequestHandlerInterface) {
                    return $handler->handle($request);
                }

                $pipeline = $this->routePipelines[$route['order']]
                    ??= $this->buildRoutePipeline($route);

                return $pipeline->handle($request);
            } catch (Throwable $error) {
                $context = $request->getAttribute(RequestContext::class);

                if ($context instanceof RequestContext) {
                    $context->update($request);
                }

                throw $error;
            }
        }

        $allowed = $this->allowedMethods($path);

        if ($allowed !== []) {
            if ($this->throwHttpExceptions) {
                throw new PublicMethodNotAllowedException($allowed);
            }

            if ($this->methodNotAllowedHandler !== null) {
                $response = $this->handleCustomResponse($this->methodNotAllowedHandler, $request, 405);

                if (!$response->hasHeader('Allow')) {
                    $response = $response->withHeader('Allow', \implode(', ', $allowed));
                }

                return $response;
            }

            return new Response(
                405,
                ['Allow' => \implode(', ', $allowed), 'Content-Type' => 'text/plain'],
                'Method Not Allowed',
            );
        }

        if ($this->throwHttpExceptions) {
            throw new PublicNotFoundException();
        }

        return $this->handleCustomResponse($this->notFoundHandler, $request, 404);
    }

    /**
     * @param array{method: string, path: string, handler: callable|array<array-key, mixed>|RequestHandlerInterface, regex: string, params: list<string>, order: int, name: string|null, namePrefix: string, middleware: list<MiddlewareInterface|callable>} $route
     */
    private function buildRoutePipeline(array $route): RequestHandlerInterface
    {
        $action = new CallableHandler(function (ServerRequestInterface $current) use ($route): ResponseInterface {
            $result = $this->invokeRoute($route, $current);

            return $this->resolveRouteResult($result, $current);
        });

        $pipeline = $action;

        for ($index = \count($route['middleware']) - 1; $index >= 0; $index--) {
            $middleware = $route['middleware'][$index];
            $normalized = $middleware instanceof MiddlewareInterface
                ? $middleware
                : new CallableMiddleware($middleware);

            $pipeline = new MiddlewareHandler($normalized, $pipeline);
        }

        return $pipeline;
    }

    /**
     * @param RequestHandlerInterface|callable $handler
     */
    private function handleCustomResponse(
        RequestHandlerInterface|callable $handler,
        ServerRequestInterface $request,
        int $defaultStatus = 200,
    ): ResponseInterface {
        if ($handler instanceof RequestHandlerInterface) {
            return $handler->handle($request);
        }

        $result = $handler($request);

        while ($result instanceof Future) {
            $result = await($result);
        }

        if ($result instanceof ResponseInterface) {
            return $result;
        }

        return $this->contentNegotiator->toResponse($result, $request, $defaultStatus);
    }

    /**
     * @param array{method: string, path: string, handler: callable|array<array-key, mixed>|RequestHandlerInterface, regex: string, params: list<string>, order: int, name: string|null, namePrefix: string, middleware: list<MiddlewareInterface|callable>} $route
     */
    private function invokeRoute(array $route, ServerRequestInterface $request): mixed
    {
        $handler = $route['handler'];

        if ($handler instanceof RequestHandlerInterface) {
            return $handler->handle($request);
        }

        $resolved = $this->controllerResolver->resolve($handler);
        $arguments = $this->argumentResolver->resolve($resolved->getReflection(), $request);

        return $resolved->invoke($arguments);
    }

    private function resolveRouteResult(mixed $result, ServerRequestInterface $request): ResponseInterface
    {
        while ($result instanceof Future) {
            $result = await($result);
        }

        if ($result instanceof ResponseInterface) {
            return $result;
        }

        return $this->contentNegotiator->toResponse($result, $request);
    }

    private function applyGroupPrefix(string $path): string
    {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('Route path must start with "/"');
        }

        $prefix = '';

        foreach ($this->groupStack as $group) {
            $prefix .= $group['prefix'];
        }

        if ($prefix === '') {
            return $path;
        }

        return $path === '/' ? $prefix : $prefix . $path;
    }

    /**
     * @param array<array-key, mixed> $handler
     */
    private static function validateControllerArray(array $handler): void
    {
        if (\count($handler) !== 2 || !\array_key_exists(0, $handler) || !\array_key_exists(1, $handler)) {
            throw new InvalidArgumentException('Controller array must be [class-or-object, method]');
        }

        $target = $handler[0];
        $method = $handler[1];

        if (!\is_object($target) && (!\is_string($target) || $target === '')) {
            throw new InvalidArgumentException('Controller target must be a class name or object');
        }

        if (!\is_string($method) || $method === '') {
            throw new InvalidArgumentException('Controller method name must be a non-empty string');
        }
    }

    /**
     * @param array<array-key, mixed> $options
     */
    private static function isOptionsArray(array $options): bool
    {
        if ($options === []) {
            return false;
        }

        foreach ($options as $key => $_) {
            if (
                \is_string($key)
                && \in_array($key, ['middleware', 'name', 'namePrefix', 'as'], true)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $middleware
     * @return list<MiddlewareInterface|callable>
     */
    private static function normalizeMiddlewareList(mixed $middleware): array
    {
        if ($middleware === null || $middleware === []) {
            return [];
        }

        if ($middleware instanceof MiddlewareInterface || \is_callable($middleware)) {
            return [$middleware];
        }

        if (!\is_array($middleware)) {
            throw new InvalidArgumentException('Middleware must be callable, MiddlewareInterface or an array of them');
        }

        $result = [];

        foreach ($middleware as $item) {
            if ($item instanceof MiddlewareInterface || \is_callable($item)) {
                $result[] = $item;
                continue;
            }

            if (\is_array($item)) {
                foreach (self::normalizeMiddlewareList($item) as $nested) {
                    $result[] = $nested;
                }

                continue;
            }

            throw new InvalidArgumentException('Middleware must be callable, MiddlewareInterface or an array of them');
        }

        return $result;
    }

    /**
     * @param array<string, string> $values
     */
    private static function substitutePath(string $path, array $values): string
    {
        $result = '';
        $length = \strlen($path);
        $index = 0;

        while ($index < $length) {
            if ($path[$index] === '{') {
                $depth = 1;
                $cursor = $index + 1;

                while ($cursor < $length && $depth > 0) {
                    if ($path[$cursor] === '{') {
                        $depth++;
                    } elseif ($path[$cursor] === '}') {
                        $depth--;
                    }

                    $cursor++;
                }

                $inner = \substr($path, $index + 1, $cursor - $index - 2);
                $colon = \strpos($inner, ':');
                $name = $colon === false ? $inner : \substr($inner, 0, $colon);
                $result .= $values[$name] ?? '';
                $index = $cursor;

                continue;
            }

            $next = \strpos($path, '{', $index);
            $chunk = $next === false ? \substr($path, $index) : \substr($path, $index, $next - $index);
            $result .= $chunk;
            $index = $next === false ? $length : $next;
        }

        return $result;
    }

    /**
     * @param array<int|string, string> $matches
     * @return array{method: string, path: string, handler: callable|array<array-key, mixed>|RequestHandlerInterface, regex: string, params: list<string>, order: int, name: string|null, namePrefix: string, middleware: list<MiddlewareInterface|callable>}|null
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
