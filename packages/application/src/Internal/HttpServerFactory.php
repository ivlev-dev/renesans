<?php

declare(strict_types=1);

namespace Renesans\Application\Internal;

use Psr\Container\ContainerInterface;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Renesans\Application\Application;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\DI\Container;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Server\ServerOptions;
use Throwable;

/**
 * Creates the HTTP server from configuration, container entries or callable factories.
 *
 * @internal
 */
final class HttpServerFactory
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function buildServer(
        string $address,
        ServerOptions $serverOptions,
        HttpServerOptions $options,
    ): HttpServer {
        $configured = $this->app->config('http.server');

        if ($configured === null) {
            $configured = $this->app->config('http.server_factory');
        }

        if ($configured === null) {
            $container = $this->app->getContainer();

            if ($container->isRegistered(HttpServer::class)) {
                $resolved = $this->app->get(HttpServer::class);

                if ($resolved instanceof HttpServer) {
                    return $resolved;
                }

                if (is_callable($resolved)) {
                    return $this->invokeServerFactory($resolved, $address, $serverOptions, $options);
                }

                throw new ApplicationException(
                    'Container service ' . HttpServer::class . ' must be an HttpServer or a factory callable',
                );
            }

            return new HttpServer($address, $serverOptions, $this->app->getLoop(), $options);
        }

        return $this->resolveConfiguredServer($configured, $address, $serverOptions, $options);
    }

    private function resolveConfiguredServer(
        mixed $configured,
        string $address,
        ServerOptions $serverOptions,
        HttpServerOptions $options,
    ): HttpServer {
        if ($configured instanceof HttpServer) {
            return $configured;
        }

        if (is_string($configured)) {
            if (trim($configured) === '') {
                throw new ApplicationException("Configuration 'http.server' must not be an empty string");
            }

            if ($this->app->getContainer()->isRegistered($configured)) {
                try {
                    $resolved = $this->app->get($configured);
                } catch (Throwable $error) {
                    throw new ApplicationException(
                        "Cannot resolve HTTP server '$configured': " . $error->getMessage(),
                        0,
                        $error,
                    );
                }

                if ($resolved instanceof HttpServer) {
                    return $resolved;
                }

                if (is_callable($resolved)) {
                    return $this->invokeServerFactory($resolved, $address, $serverOptions, $options);
                }

                throw new ApplicationException(
                    "Configured HTTP server service '$configured' must be an HttpServer or a factory callable",
                );
            }

            if ($configured === HttpServer::class) {
                return new HttpServer($address, $serverOptions, $this->app->getLoop(), $options);
            }

            if (class_exists($configured)) {
                try {
                    $resolved = $this->app->get($configured);
                } catch (Throwable $error) {
                    throw new ApplicationException(
                        "Cannot resolve HTTP server '$configured': " . $error->getMessage(),
                        0,
                        $error,
                    );
                }

                if ($resolved instanceof HttpServer) {
                    return $resolved;
                }

                if (is_callable($resolved)) {
                    return $this->invokeServerFactory($resolved, $address, $serverOptions, $options);
                }

                throw new ApplicationException(
                    "Configured HTTP server class '$configured' must be an HttpServer or a factory callable",
                );
            }

            if (is_callable($configured)) {
                return $this->invokeServerFactory($configured, $address, $serverOptions, $options);
            }

            throw new ApplicationException("Cannot resolve '$configured' from configuration 'http.server'");
        }

        if (is_callable($configured)) {
            return $this->invokeServerFactory($configured, $address, $serverOptions, $options);
        }

        throw new ApplicationException(
            "Configuration 'http.server' must be an HttpServer instance, a service id, a callable factory or a class name",
        );
    }

    private function invokeServerFactory(
        callable $factory,
        string $address,
        ServerOptions $serverOptions,
        HttpServerOptions $options,
    ): HttpServer {
        $reflection = $this->serverFactoryReflection($factory);
        $overrides = [];

        foreach ($reflection->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                continue;
            }

            [$found, $value] = $this->resolveFactoryParameter($parameter, $address, $serverOptions, $options);

            if ($found) {
                $overrides[$parameter->getName()] = $value;
            }
        }

        try {
            $result = $this->app->getContainer()->invoke($factory, $overrides);
        } catch (Throwable $error) {
            throw new ApplicationException(
                'Failed to create HTTP server from factory: ' . $error->getMessage(),
                0,
                $error,
            );
        }

        if (!$result instanceof HttpServer) {
            throw new ApplicationException('HTTP server factory must return ' . HttpServer::class);
        }

        return $result;
    }

    private function serverFactoryReflection(callable $factory): ReflectionFunctionAbstract
    {
        if ($factory instanceof \Closure) {
            return new ReflectionFunction($factory);
        }

        if (is_array($factory)) {
            return new ReflectionMethod($factory[0], $factory[1]);
        }

        if (is_string($factory)) {
            if (str_contains($factory, '::')) {
                [$class, $method] = explode('::', $factory, 2);

                return new ReflectionMethod($class, $method);
            }

            return new ReflectionFunction($factory);
        }

        if (is_object($factory)) {
            return new ReflectionMethod($factory, '__invoke');
        }

        throw new ApplicationException('Invalid HTTP server factory callable');
    }

    /**
     * @return array{bool, mixed}
     */
    private function resolveFactoryParameter(
        ReflectionParameter $parameter,
        string $address,
        ServerOptions $serverOptions,
        HttpServerOptions $options,
    ): array {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            $name = $type->getName();

            $known = match ($name) {
                Application::class => $this->app,
                HttpServerOptions::class => $options,
                ServerOptions::class => $serverOptions,
                EventLoop::class => $this->app->getLoop(),
                Container::class => $this->app->getContainer(),
                ContainerInterface::class => $this->app->getContainer(),
                Config::class => $this->app->getConfig(),
                Env::class => $this->app->getEnv(),
                default => null,
            };

            if ($known !== null) {
                return [true, $known];
            }

            if ($this->app->getContainer()->isRegistered($name)) {
                return [true, $this->app->get($name)];
            }
        }

        if ($type instanceof ReflectionNamedType && $type->isBuiltin() && $type->getName() === 'string') {
            $parameterName = $parameter->getName();

            if ($parameterName === 'address' || $parameterName === 'host') {
                return [true, $address];
            }
        }

        if ($type === null) {
            $parameterName = $parameter->getName();
            $byName = match ($parameterName) {
                'address', 'host' => $address,
                'serverOptions', 'server_options' => $serverOptions,
                'options', 'httpOptions', 'http_options', 'httpServerOptions' => $options,
                'loop', 'eventLoop' => $this->app->getLoop(),
                'app', 'application' => $this->app,
                default => null,
            };

            if ($byName !== null) {
                return [true, $byName];
            }
        }

        if ($parameter->isDefaultValueAvailable()) {
            return [true, $parameter->getDefaultValue()];
        }

        if ($type instanceof ReflectionNamedType && $type->allowsNull()) {
            return [true, null];
        }

        return [false, null];
    }
}
