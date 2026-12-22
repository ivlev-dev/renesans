<?php

declare(strict_types=1);

namespace Renesans\Application;

use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Coroutine\Coroutine;
use Renesans\DI\Container;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\SignalWatcher;
use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\Dev\ErrorRenderer;
use Renesans\Http\Dev\ErrorRendererInterface;
use Renesans\Http\Dev\HtmlErrorRenderer;
use Renesans\Http\Dev\JsonErrorRenderer;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\RequestScopeInterface;
use Renesans\Http\Router;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;
use Throwable;

final class HttpKernel
{
    private readonly Application $app;

    private ?HttpServer $server = null;

    private bool $configured = false;

    public function __construct(Application $app, ?HttpServer $server = null)
    {
        $this->app = $app;

        if ($server !== null) {
            $this->server = $server;
        }
    }

    public function getHttpServer(): HttpServer
    {
        if ($this->server === null) {
            $address = $this->app->config('http.address', '127.0.0.1:8080');

            if (!is_string($address)) {
                throw new ApplicationException("Configuration 'http.address' must be a string");
            }

            $options = $this->buildOptions();
            $serverOptions = $this->buildServerOptions();
            $this->server = $this->buildServer($address, $serverOptions, $options);
        }

        if (!$this->configured) {
            $this->configure();
            $this->configured = true;
        }

        return $this->server;
    }

    public function start(): void
    {
        if (!$this->app->isBooted()) {
            $this->app->boot();
        }

        $this->getHttpServer()->start();
    }

    public function stop(?float $timeout = null): void
    {
        if ($this->server !== null && $this->server->isRunning()) {
            $this->server->stop($timeout);
        }

        $this->app->getLoop()->stop();
    }

    public function run(): void
    {
        $this->start();
        $server = $this->getHttpServer();
        $loop = $this->app->getLoop();
        $shutdownTimeout = $this->resolveShutdownTimeout();
        $shutdownStarted = false;

        $watcher = null;
        $reloadWatcher = null;

        if (\extension_loaded('pcntl') && \function_exists('pcntl_signal')) {
            $watcher = $loop->onSignal(
                [\SIGTERM, \SIGINT],
                function (int $signal, SignalWatcher $signalWatcher) use ($server, $loop, $shutdownTimeout, &$shutdownStarted): void {
                    if ($shutdownStarted) {
                        if ($server->isRunning()) {
                            $server->stop(0.0);
                        }

                        $loop->stop();

                        return;
                    }

                    $shutdownStarted = true;

                    Coroutine::createOn($loop, function () use ($server, $loop, $signalWatcher, $shutdownTimeout): void {
                        try {
                            if ($server->isRunning()) {
                                $server->stop($shutdownTimeout);
                            }
                        } finally {
                            try {
                                $signalWatcher->cancel();
                            } catch (\Throwable) {
                            }

                            $loop->stop();
                        }
                    });
                },
            );

            $reloadWatcher = $loop->onSignal(
                [\SIGHUP, \SIGUSR1],
                function () use ($server): void {
                    if (!$server->isRunning()) {
                        return;
                    }

                    try {
                        $server->reloadTlsCertificates();
                    } catch (\Throwable) {
                    }
                },
            );
        }

        try {
            $loop->run();
        } finally {
            foreach ([$watcher, $reloadWatcher] as $signalWatcher) {
                if ($signalWatcher === null) {
                    continue;
                }

                try {
                    $signalWatcher->cancel();
                } catch (\Throwable) {
                }
            }

            if ($server->isRunning()) {
                $server->stop(0.0);
            }

            $this->app->shutdown();
        }
    }

    public function isRunning(): bool
    {
        return $this->server !== null && $this->server->isRunning();
    }

    private function configure(): void
    {
        $server = $this->server;

        if ($server === null) {
            return;
        }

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

    private function resolveShutdownTimeout(): float
    {
        $value = $this->app->config('http.shutdown_timeout', 5.0);

        if (!is_int($value) && !is_float($value)) {
            throw new ApplicationException("Configuration 'http.shutdown_timeout' must be a number");
        }

        $timeout = (float) $value;

        if (!is_finite($timeout) || $timeout < 0.0) {
            throw new ApplicationException("Configuration 'http.shutdown_timeout' must be a finite non-negative number");
        }

        return $timeout;
    }

    private function buildServer(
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

    private function buildOptions(): HttpServerOptions
    {
        $raw = $this->app->config('http.options', []);

        if ($raw === null) {
            $raw = [];
        }

        if ($raw instanceof HttpServerOptions) {
            return $raw;
        }

        if (!is_array($raw)) {
            throw new ApplicationException("Configuration 'http.options' must be an array");
        }

        $defaults = new HttpServerOptions();
        $values = [
            'maxRequestLineBytes' => $defaults->maxRequestLineBytes,
            'maxHeaderBytes' => $defaults->maxHeaderBytes,
            'maxHeaderCount' => $defaults->maxHeaderCount,
            'maxBodyBytes' => $defaults->maxBodyBytes,
            'keepAliveTimeout' => $defaults->keepAliveTimeout,
            'readChunkSize' => $defaults->readChunkSize,
            'includeDateHeader' => $defaults->includeDateHeader,
            'http2Enabled' => $defaults->http2Enabled,
            'http2MaxConcurrentStreams' => $defaults->http2MaxConcurrentStreams,
            'http2MaxFrameSize' => $defaults->http2MaxFrameSize,
            'http2InitialWindowSize' => $defaults->http2InitialWindowSize,
            'compression' => $defaults->compression,
            'requestHeaderTimeout' => $defaults->requestHeaderTimeout,
            'requestBodyTimeout' => $defaults->requestBodyTimeout,
            'maxLeadingEmptyLines' => $defaults->maxLeadingEmptyLines,
        ];

        $mapping = [
            'max_request_line_bytes' => ['maxRequestLineBytes', 'int'],
            'max_header_bytes' => ['maxHeaderBytes', 'int'],
            'max_header_count' => ['maxHeaderCount', 'int'],
            'max_body_bytes' => ['maxBodyBytes', 'int'],
            'keep_alive_timeout' => ['keepAliveTimeout', 'float'],
            'read_chunk_size' => ['readChunkSize', 'int'],
            'include_date_header' => ['includeDateHeader', 'bool'],
            'http2_enabled' => ['http2Enabled', 'bool'],
            'http2_max_concurrent_streams' => ['http2MaxConcurrentStreams', 'int'],
            'http2_max_frame_size' => ['http2MaxFrameSize', 'int'],
            'http2_initial_window_size' => ['http2InitialWindowSize', 'int'],
            'request_header_timeout' => ['requestHeaderTimeout', 'float'],
            'request_body_timeout' => ['requestBodyTimeout', 'float'],
            'max_leading_empty_lines' => ['maxLeadingEmptyLines', 'int'],
        ];

        foreach ($raw as $key => $value) {
            if (!is_string($key)) {
                throw new ApplicationException("Unknown HTTP option '" . (string) $key . "'");
            }

            if ($key === 'compression') {
                $values['compression'] = $this->buildCompressionOptions($value);

                continue;
            }

            if (!isset($mapping[$key])) {
                throw new ApplicationException("Unknown HTTP option '$key'");
            }

            [$property, $type] = $mapping[$key];

            $values[$property] = match ($type) {
                'int' => $this->requireIntOption($value, $key),
                'float' => $this->requireFloatOption($value, $key),
                'bool' => $this->requireBoolOption($value, $key),
            };
        }

        try {
            return new HttpServerOptions(
                maxRequestLineBytes: self::intOptionValue($values['maxRequestLineBytes']),
                maxHeaderBytes: self::intOptionValue($values['maxHeaderBytes']),
                maxHeaderCount: self::intOptionValue($values['maxHeaderCount']),
                maxBodyBytes: self::intOptionValue($values['maxBodyBytes']),
                keepAliveTimeout: self::floatOptionValue($values['keepAliveTimeout']),
                readChunkSize: self::intOptionValue($values['readChunkSize']),
                includeDateHeader: self::boolOptionValue($values['includeDateHeader']),
                http2Enabled: self::boolOptionValue($values['http2Enabled']),
                http2MaxConcurrentStreams: self::intOptionValue($values['http2MaxConcurrentStreams']),
                http2MaxFrameSize: self::intOptionValue($values['http2MaxFrameSize']),
                http2InitialWindowSize: self::intOptionValue($values['http2InitialWindowSize']),
                compression: self::compressionOptionValue($values['compression']),
                requestHeaderTimeout: self::floatOptionValue($values['requestHeaderTimeout']),
                requestBodyTimeout: self::floatOptionValue($values['requestBodyTimeout']),
                maxLeadingEmptyLines: self::intOptionValue($values['maxLeadingEmptyLines']),
            );
        } catch (InvalidArgumentException $error) {
            throw new ApplicationException('Invalid HTTP options: ' . $error->getMessage(), 0, $error);
        }
    }

    private function buildServerOptions(): ServerOptions
    {
        $raw = $this->app->config('http.server_options', []);

        if ($raw === null) {
            $raw = [];
        }

        if ($raw instanceof ServerOptions) {
            return $raw;
        }

        if (!is_array($raw)) {
            throw new ApplicationException("Configuration 'http.server_options' must be an array or ServerOptions");
        }

        $defaults = new ServerOptions();
        $values = [
            'backlog' => $defaults->backlog,
            'maxConnections' => $defaults->maxConnections,
            'readTimeout' => $defaults->readTimeout,
            'writeTimeout' => $defaults->writeTimeout,
            'readChunkSize' => $defaults->readChunkSize,
            'reusePort' => $defaults->reusePort,
            'tls' => $defaults->tls,
            'idleTimeout' => $defaults->idleTimeout,
        ];

        $mapping = [
            'backlog' => ['backlog', 'int'],
            'max_connections' => ['maxConnections', 'int'],
            'read_timeout' => ['readTimeout', 'float'],
            'write_timeout' => ['writeTimeout', 'float'],
            'read_chunk_size' => ['readChunkSize', 'int'],
            'reuse_port' => ['reusePort', 'bool'],
            'idle_timeout' => ['idleTimeout', 'float'],
        ];

        foreach ($raw as $key => $value) {
            if (!is_string($key)) {
                throw new ApplicationException("Unknown server option '" . (string) $key . "'");
            }

            if ($key === 'tls') {
                $values['tls'] = $this->buildTlsOptions($value);

                continue;
            }

            if (!isset($mapping[$key])) {
                throw new ApplicationException("Unknown server option '$key'");
            }

            [$property, $type] = $mapping[$key];

            $values[$property] = match ($type) {
                'int' => $this->requireIntOption($value, $key, 'server'),
                'float' => $this->requireFloatOption($value, $key, 'server'),
                'bool' => $this->requireBoolOption($value, $key, 'server'),
            };
        }

        try {
            return new ServerOptions(
                backlog: self::intOptionValue($values['backlog']),
                maxConnections: self::intOptionValue($values['maxConnections']),
                readTimeout: self::floatOptionValue($values['readTimeout']),
                writeTimeout: self::floatOptionValue($values['writeTimeout']),
                readChunkSize: self::intOptionValue($values['readChunkSize']),
                reusePort: self::boolOptionValue($values['reusePort']),
                tls: self::tlsOptionValue($values['tls']),
                idleTimeout: self::floatOptionValue($values['idleTimeout']),
            );
        } catch (InvalidArgumentException $error) {
            throw new ApplicationException('Invalid server options: ' . $error->getMessage(), 0, $error);
        }
    }

    private function buildCompressionOptions(mixed $value): CompressionOptions
    {
        if ($value instanceof CompressionOptions) {
            return $value;
        }

        if (is_bool($value)) {
            try {
                return new CompressionOptions(enabled: $value);
            } catch (InvalidArgumentException $error) {
                throw new ApplicationException('Invalid HTTP option compression: ' . $error->getMessage(), 0, $error);
            }
        }

        if (!is_array($value)) {
            throw new ApplicationException(
                "HTTP option 'compression' must be an array, a boolean or a CompressionOptions instance",
            );
        }

        $defaults = new CompressionOptions();
        $values = [
            'enabled' => $defaults->enabled,
            'algorithms' => $defaults->algorithms,
            'gzipLevel' => $defaults->gzipLevel,
            'zstdLevel' => $defaults->zstdLevel,
            'brotliLevel' => $defaults->brotliLevel,
            'deflateLevel' => $defaults->deflateLevel,
            'minSize' => $defaults->minSize,
            'compressibleTypes' => $defaults->compressibleTypes,
            'addVary' => $defaults->addVary,
            'weakEtag' => $defaults->weakEtag,
        ];

        $mapping = [
            'enabled' => ['enabled', 'bool'],
            'algorithms' => ['algorithms', 'string_list'],
            'gzip_level' => ['gzipLevel', 'int'],
            'zstd_level' => ['zstdLevel', 'int'],
            'brotli_level' => ['brotliLevel', 'int'],
            'deflate_level' => ['deflateLevel', 'int'],
            'min_size' => ['minSize', 'int'],
            'compressible_types' => ['compressibleTypes', 'string_list'],
            'add_vary' => ['addVary', 'bool'],
            'weak_etag' => ['weakEtag', 'bool'],
        ];

        foreach ($value as $key => $option) {
            if (!is_string($key) || !isset($mapping[$key])) {
                throw new ApplicationException("Unknown compression option '" . (string) $key . "'");
            }

            [$property, $type] = $mapping[$key];

            $values[$property] = match ($type) {
                'int' => $this->requireIntOption($option, $key, 'compression'),
                'bool' => $this->requireBoolOption($option, $key, 'compression'),
                'string_list' => $this->requireStringListOption($option, $key),
            };
        }

        try {
            return new CompressionOptions(
                enabled: self::boolOptionValue($values['enabled']),
                algorithms: self::stringListOptionValue($values['algorithms']),
                gzipLevel: self::intOptionValue($values['gzipLevel']),
                zstdLevel: self::intOptionValue($values['zstdLevel']),
                brotliLevel: self::intOptionValue($values['brotliLevel']),
                deflateLevel: self::intOptionValue($values['deflateLevel']),
                minSize: self::intOptionValue($values['minSize']),
                compressibleTypes: self::stringListOptionValue($values['compressibleTypes']),
                addVary: self::boolOptionValue($values['addVary']),
                weakEtag: self::boolOptionValue($values['weakEtag']),
            );
        } catch (InvalidArgumentException $error) {
            throw new ApplicationException('Invalid compression options: ' . $error->getMessage(), 0, $error);
        }
    }

    private function buildTlsOptions(mixed $value): ?TlsOptions
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof TlsOptions) {
            return $value;
        }

        if (!is_array($value)) {
            throw new ApplicationException("Server option 'tls' must be an array, a TlsOptions instance or null");
        }

        $localCert = null;
        $localKey = null;
        $passphrase = null;
        $alpnProtocols = [];
        $verifyPeer = false;
        $ciphers = null;
        $handshakeTimeout = 5.0;
        $allowSelfSigned = false;
        $verifyPeerName = true;
        $minimumTlsVersion = '1.2';

        foreach ($value as $key => $option) {
            if (!is_string($key)) {
                throw new ApplicationException("Unknown TLS option '" . (string) $key . "'");
            }

            switch ($key) {
                case 'local_cert':
                case 'cert':
                    if (!is_string($option) || trim($option) === '') {
                        throw new ApplicationException("TLS option '$key' must be a non-empty string");
                    }
                    $localCert = $option;
                    break;
                case 'local_key':
                case 'key':
                    if ($option !== null && !is_string($option)) {
                        throw new ApplicationException("TLS option '$key' must be a string or null");
                    }
                    $localKey = $option;
                    break;
                case 'passphrase':
                    if ($option !== null && !is_string($option)) {
                        throw new ApplicationException("TLS option 'passphrase' must be a string or null");
                    }
                    $passphrase = $option;
                    break;
                case 'alpn_protocols':
                    $alpnProtocols = $this->requireStringListOption($option, 'alpn_protocols');
                    break;
                case 'verify_peer':
                    $verifyPeer = $this->requireBoolOption($option, 'verify_peer', 'TLS');
                    break;
                case 'ciphers':
                    if ($option !== null && !is_string($option)) {
                        throw new ApplicationException("TLS option 'ciphers' must be a string or null");
                    }
                    $ciphers = $option;
                    break;
                case 'handshake_timeout':
                    $handshakeTimeout = $this->requireFloatOption($option, 'handshake_timeout', 'TLS');
                    break;
                case 'allow_self_signed':
                    $allowSelfSigned = $this->requireBoolOption($option, 'allow_self_signed', 'TLS');
                    break;
                case 'verify_peer_name':
                    $verifyPeerName = $this->requireBoolOption($option, 'verify_peer_name', 'TLS');
                    break;
                case 'minimum_tls_version':
                    if (!is_string($option)) {
                        throw new ApplicationException("TLS option 'minimum_tls_version' must be a string");
                    }
                    $minimumTlsVersion = $option;
                    break;
                default:
                    throw new ApplicationException("Unknown TLS option '$key'");
            }
        }

        if ($localCert === null) {
            throw new ApplicationException("TLS option 'local_cert' is required");
        }

        try {
            return new TlsOptions(
                localCert: $localCert,
                localKey: $localKey,
                passphrase: $passphrase,
                alpnProtocols: $alpnProtocols,
                verifyPeer: $verifyPeer,
                ciphers: $ciphers,
                handshakeTimeout: $handshakeTimeout,
                allowSelfSigned: $allowSelfSigned,
                verifyPeerName: $verifyPeerName,
                minimumTlsVersion: $minimumTlsVersion,
            );
        } catch (InvalidArgumentException $error) {
            throw new ApplicationException('Invalid TLS options: ' . $error->getMessage(), 0, $error);
        }
    }

    private function requireIntOption(mixed $value, string $key, string $prefix = 'HTTP'): int
    {
        if (!is_int($value)) {
            throw new ApplicationException(sprintf('%s option \'%s\' must be an integer', $prefix, $key));
        }

        return $value;
    }

    private function requireFloatOption(mixed $value, string $key, string $prefix = 'HTTP'): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw new ApplicationException(sprintf('%s option \'%s\' must be a number', $prefix, $key));
        }

        return (float) $value;
    }

    private function requireBoolOption(mixed $value, string $key, string $prefix = 'HTTP'): bool
    {
        if (!is_bool($value)) {
            throw new ApplicationException(sprintf('%s option \'%s\' must be a boolean', $prefix, $key));
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private function requireStringListOption(mixed $value, string $key): array
    {
        if (!is_array($value)) {
            throw new ApplicationException(sprintf("HTTP option '%s' must be a list of strings", $key));
        }

        $list = [];

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new ApplicationException(sprintf("HTTP option '%s' must be a list of strings", $key));
            }

            $list[] = $item;
        }

        return $list;
    }

    private static function intOptionValue(mixed $value): int
    {
        if (!is_int($value)) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected integer');
        }

        return $value;
    }

    private static function floatOptionValue(mixed $value): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected number');
        }

        return (float) $value;
    }

    private static function boolOptionValue(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected boolean');
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function stringListOptionValue(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected string list');
        }

        $list = [];

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new ApplicationException('Internal HTTP option type mismatch: expected string list');
            }

            $list[] = $item;
        }

        return $list;
    }

    private static function compressionOptionValue(mixed $value): CompressionOptions
    {
        if (!$value instanceof CompressionOptions) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected CompressionOptions');
        }

        return $value;
    }

    private static function tlsOptionValue(mixed $value): ?TlsOptions
    {
        if ($value !== null && !$value instanceof TlsOptions) {
            throw new ApplicationException('Internal server option type mismatch: expected TlsOptions');
        }

        return $value;
    }
}
