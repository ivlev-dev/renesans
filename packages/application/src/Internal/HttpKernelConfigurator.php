<?php

declare(strict_types=1);

namespace Renesans\Application\Internal;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Application\Application;
use Renesans\Application\ContainerRequestScope;
use Renesans\Application\ContainerServiceResolver;
use Renesans\Application\Exception\ApplicationException;
use Renesans\DI\Container;
use Renesans\Http\Dev\ErrorRenderer;
use Renesans\Http\Dev\ErrorRendererInterface;
use Renesans\Http\Dev\HtmlErrorRenderer;
use Renesans\Http\Dev\JsonErrorRenderer;
use Renesans\Http\HttpServer;
use Renesans\Http\RequestScopeInterface;
use Renesans\Http\Router;

/**
 * Resolves and applies the http.* configuration to an HTTP server.
 *
 * @internal
 */
final class HttpKernelConfigurator
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function configure(HttpServer $server): void
    {
        $handler = $this->resolveHandler($this->app->config('http.handler'));

        if (!$handler instanceof RequestHandlerInterface && !is_callable($handler)) {
            throw new ApplicationException(
                'HTTP handler must be a callable or implement ' . RequestHandlerInterface::class,
            );
        }

        $server->setHandler($handler);

        $middleware = $this->app->config('http.middleware', []);

        if (!is_array($middleware)) {
            throw new ApplicationException("Configuration 'http.middleware' must be an array");
        }

        foreach ($middleware as $item) {
            $resolved = $this->resolveServiceOrValue($item, 'http.middleware');

            if (!$resolved instanceof MiddlewareInterface && !is_callable($resolved)) {
                throw new ApplicationException(
                    'HTTP middleware must be a callable or implement ' . MiddlewareInterface::class,
                );
            }

            $server->use($resolved);
        }

        $errorHandler = $this->app->config('http.error_handler');

        if ($errorHandler !== null) {
            $resolved = $this->resolveServiceOrValue($errorHandler, 'http.error_handler');

            if (!is_callable($resolved)) {
                throw new ApplicationException('HTTP error handler must be callable');
            }

            $server->setErrorHandler($resolved);
        }

        $problemDetails = $this->app->config('http.problem_details', true);

        if (!is_bool($problemDetails)) {
            throw new ApplicationException("Configuration 'http.problem_details' must be a boolean");
        }

        $server->setProblemDetails($problemDetails);

        $errorDebug = $this->app->config('http.error_debug', $this->app->config('app.debug', false));

        if (!is_bool($errorDebug)) {
            throw new ApplicationException("Configuration 'http.error_debug' must be a boolean");
        }

        $server->setErrorDebug($errorDebug);

        $this->configureErrorRenderer($server);

        if ($handler instanceof Router) {
            $this->configureRouter($handler);
        }

        $requestScope = $this->resolveRequestScope($server);

        if ($requestScope !== null) {
            $server->setRequestScope($requestScope);
        }

        $dispatcher = $this->resolveEventDispatcher();

        if ($dispatcher !== null) {
            $server->setEventDispatcher($dispatcher);
        }
    }

    private function configureErrorRenderer(HttpServer $server): void
    {
        $configured = $this->app->config('http.error_renderer');

        if ($configured === null || $configured === false) {
            return;
        }

        if ($configured === true) {
            $renderer = new ErrorRenderer(
                new HtmlErrorRenderer(projectRoot: $this->app->basePath()),
                new JsonErrorRenderer(),
            );
        } elseif (is_string($configured)) {
            if (trim($configured) === '') {
                throw new ApplicationException("Configuration 'http.error_renderer' must not be an empty string");
            }

            $renderer = $this->resolveString($configured, 'http.error_renderer');
        } elseif ($configured instanceof ErrorRendererInterface) {
            $renderer = $configured;
        } else {
            throw new ApplicationException(
                "Configuration 'http.error_renderer' must be a boolean, a service id or an " . ErrorRendererInterface::class . ' instance',
            );
        }

        if (!$renderer instanceof ErrorRendererInterface) {
            throw new ApplicationException(
                "Configuration 'http.error_renderer' must resolve to " . ErrorRendererInterface::class,
            );
        }

        $server->setErrorRenderer($renderer);
    }

    private function configureRouter(Router $router): void
    {
        $container = $this->app->getContainer();

        if ($router->getArgumentResolver()->getServiceResolver() === null) {
            $router->getArgumentResolver()->setServiceResolver(new ContainerServiceResolver($container, false));
        }

        if ($router->getControllerResolver()->getServiceResolver() === null) {
            $router->getControllerResolver()->setServiceResolver(new ContainerServiceResolver($container, true));
        }

        $bodyMapper = $this->app->config('http.body_mapper');

        if ($bodyMapper !== null) {
            $router->setBodyMapper($this->resolveConfiguredValue($bodyMapper, 'http.body_mapper'));
        }

        $validator = $this->app->config('http.validator');

        if ($validator !== null) {
            $router->setValidator($this->resolveConfiguredValue($validator, 'http.validator'));
        }
    }

    private function resolveConfiguredValue(mixed $value, string $configKey): mixed
    {
        if (is_string($value)) {
            return $this->resolveString($value, $configKey);
        }

        return $value;
    }

    private function resolveEventDispatcher(): ?EventDispatcherInterface
    {
        $container = $this->app->getContainer();
        $candidates = [
            EventDispatcherInterface::class,
            'Renesans\\Events\\EventDispatcherInterface',
            'Renesans\\Events\\EventDispatcher',
        ];

        foreach ($candidates as $id) {
            if (!$container->isRegistered($id)) {
                continue;
            }

            $dispatcher = $this->app->get($id);

            if (!$dispatcher instanceof EventDispatcherInterface) {
                throw new ApplicationException(
                    'Container service ' . $id . ' must implement ' . EventDispatcherInterface::class,
                );
            }

            return $dispatcher;
        }

        return null;
    }

    private function resolveRequestScope(HttpServer $server): ?RequestScopeInterface
    {
        $configured = $this->app->config('http.request_scope');

        if ($configured === false) {
            return null;
        }

        if ($configured !== null) {
            if ($configured instanceof RequestScopeInterface) {
                return $configured;
            }

            if (is_string($configured) && trim($configured) !== '') {
                $resolved = $this->resolveString($configured, 'http.request_scope');

                if (!$resolved instanceof RequestScopeInterface) {
                    throw new ApplicationException(
                        "Configuration 'http.request_scope' must resolve to " . RequestScopeInterface::class,
                    );
                }

                return $resolved;
            }

            throw new ApplicationException(
                "Configuration 'http.request_scope' must be a RequestScopeInterface instance, a service id or false",
            );
        }

        if ($server->getRequestScope() !== null) {
            return null;
        }

        return new ContainerRequestScope($this->app->getContainer());
    }

    private function resolveHandler(mixed $handler): mixed
    {
        if ($handler === null) {
            throw new ApplicationException("Configuration 'http.handler' is required");
        }

        if ($handler instanceof RequestHandlerInterface || is_callable($handler)) {
            return $handler;
        }

        if (!is_string($handler)) {
            throw new ApplicationException(
                'HTTP handler must be a string, a callable or implement ' . RequestHandlerInterface::class,
            );
        }

        return $this->resolveString($handler, 'http.handler');
    }

    private function resolveServiceOrValue(mixed $value, string $configKey): mixed
    {
        if ($value instanceof MiddlewareInterface || is_callable($value)) {
            return $value;
        }

        if (!is_string($value)) {
            throw new ApplicationException("Configuration '$configKey' entries must be strings or callables");
        }

        return $this->resolveString($value, $configKey);
    }

    private function resolveString(string $id, string $configKey): mixed
    {
        if ($this->app->has($id) || class_exists($id)) {
            return $this->app->get($id);
        }

        if (is_callable($id)) {
            return $id;
        }

        throw new ApplicationException("Cannot resolve '$id' from configuration '$configKey'");
    }
}
