<?php

declare(strict_types=1);

namespace Renesans\Application;

use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Renesans\Application\Events\ApplicationBooted;
use Renesans\Application\Events\ApplicationBooting;
use Renesans\Application\Events\ApplicationShutdown;
use Renesans\Application\Events\ApplicationShuttingDown;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\DI\ApplicationContextInterface;
use Renesans\DI\Container;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Throwable;

final class Application implements ContainerInterface, ApplicationContextInterface
{
    private readonly string $basePath;

    private readonly Config $config;

    private readonly Env $env;

    private readonly Container $container;

    private readonly EventLoop $loop;

    /** @var list<ServiceProviderInterface> */
    private array $providers = [];

    /** @var array<string, true> */
    private array $providerKeys = [];

    /** @var array<string, true> */
    private array $registeredProviderKeys = [];

    /** @var array<string, true> */
    private array $bootedProviderKeys = [];

    /** @var list<callable> */
    private array $shutdownCallbacks = [];

    private bool $booted = false;

    private bool $booting = false;

    private bool $shutdown = false;

    public function __construct(
        string $basePath,
        ?Config $config = null,
        ?Env $env = null,
        ?Container $container = null,
        ?EventLoop $loop = null,
    ) {
        $this->basePath = rtrim($basePath, \DIRECTORY_SEPARATOR);
        $this->loop = $loop ?? Loop::get();

        $resolvedEnv = $env ?? Env::fromGlobals();
        $envFile = $this->basePath . \DIRECTORY_SEPARATOR . '.env';

        if (is_file($envFile)) {
            $resolvedEnv = $resolvedEnv->withFile($envFile);
        }

        $this->env = $resolvedEnv;
        $this->container = $container ?? new Container(null, $this->loop);

        $resolvedConfig = $config;
        $configDir = $this->basePath . \DIRECTORY_SEPARATOR . 'config';

        if ($resolvedConfig === null) {
            $resolvedConfig = is_dir($configDir)
                ? Config::fromDirectory($configDir, $this->env)
                : new Config();
        }

        $this->config = $resolvedConfig;

        $this->container->value(self::class, $this);
        $this->container->value(Config::class, $this->config);
        $this->container->value(Env::class, $this->env);
        $this->container->value(Container::class, $this->container);
        $this->container->value(EventLoop::class, $this->loop);
        $this->container->alias(ContainerInterface::class, Container::class);
    }

    public static function create(string $basePath): self
    {
        return new self($basePath);
    }

    public function basePath(string $path = ''): string
    {
        if ($path === '') {
            return $this->basePath;
        }

        return $this->basePath . \DIRECTORY_SEPARATOR . ltrim($path, \DIRECTORY_SEPARATOR);
    }

    public function getContainer(): Container
    {
        return $this->container;
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function getEnv(): Env
    {
        return $this->env;
    }

    public function getLoop(): EventLoop
    {
        return $this->loop;
    }

    public function config(string $key, mixed $default = null): mixed
    {
        return $this->config->get($key, $default);
    }

    public function env(string $name, ?string $default = null): ?string
    {
        if (!$this->env->has($name)) {
            return $default;
        }

        $value = $this->env->get($name);

        if ($value === null) {
            return $default;
        }

        return (string) $value;
    }

    public function environment(): string
    {
        $value = $this->env('APP_ENV');

        if ($value !== null && $value !== '') {
            return $value;
        }

        $configured = $this->config('app.env', 'production');

        return is_string($configured) ? $configured : 'production';
    }

    public function isProduction(): bool
    {
        return $this->environment() === 'production';
    }

    public function isDevelopment(): bool
    {
        return $this->environment() === 'development';
    }

    public function isTesting(): bool
    {
        return $this->environment() === 'testing';
    }

    public function get(string $id): mixed
    {
        return $this->container->get($id);
    }

    public function has(string $id): bool
    {
        return $this->container->has($id);
    }

    public function register(ServiceProviderInterface|string $provider): self
    {
        if ($this->booted) {
            throw new ApplicationException('Cannot register service provider after the application has booted');
        }

        if ($this->booting) {
            throw new ApplicationException('Cannot register service provider while the application is booting');
        }

        if (is_string($provider)) {
            if (!$this->container->has($provider)) {
                throw new ApplicationException("Service provider '$provider' is not registered in the container");
            }

            $resolved = $this->container->get($provider);

            if (!$resolved instanceof ServiceProviderInterface) {
                throw new ApplicationException(
                    "Service '$provider' must implement " . ServiceProviderInterface::class,
                );
            }

            $provider = $resolved;
        }

        $key = $provider::class;

        if (isset($this->providerKeys[$key])) {
            return $this;
        }

        $this->providerKeys[$key] = true;
        $this->providers[] = $provider;

        return $this;
    }

    public function registerConfiguredProviders(): self
    {
        $configured = $this->config('app.providers', []);

        if (!is_array($configured)) {
            throw new ApplicationException("Configuration 'app.providers' must be an array");
        }

        foreach ($configured as $provider) {
            if (!is_string($provider) && !$provider instanceof ServiceProviderInterface) {
                throw new ApplicationException(
                    'Configured providers must be class names, service ids or ServiceProviderInterface instances',
                );
            }

            $this->register($provider);
        }

        return $this;
    }

    /**
     * @return list<ServiceProviderInterface>
     */
    public function providers(): array
    {
        return $this->providers;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        if ($this->booting) {
            throw new ApplicationException('Application is already booting');
        }

        try {
            $this->registerConfiguredProviders();
            $this->booting = true;
            $providers = $this->providers;

            foreach ($providers as $provider) {
                $key = $provider::class;

                if (isset($this->registeredProviderKeys[$key])) {
                    continue;
                }

                $provider->register($this);
                $this->registeredProviderKeys[$key] = true;
            }

            $this->dispatchEvent(new ApplicationBooting($this));

            foreach ($providers as $provider) {
                $key = $provider::class;

                if (isset($this->bootedProviderKeys[$key])) {
                    continue;
                }

                $provider->boot($this);
                $this->bootedProviderKeys[$key] = true;
            }

            $this->booted = true;
            $this->dispatchEvent(new ApplicationBooted($this));
        } catch (Throwable $error) {
            $this->booted = false;
            throw $error;
        } finally {
            $this->booting = false;
        }
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    public function isShutdown(): bool
    {
        return $this->shutdown;
    }

    public function onShutdown(callable $callback): void
    {
        $this->shutdownCallbacks[] = $callback;
    }

    public function shutdown(): void
    {
        if ($this->shutdown) {
            return;
        }

        $this->shutdown = true;
        $errors = [];
        $dispatcher = null;

        try {
            $dispatcher = $this->resolveEventDispatcher();
        } catch (Throwable $error) {
            $errors[] = $error;
        }

        if ($dispatcher !== null) {
            try {
                $dispatcher->dispatch(new ApplicationShuttingDown($this));
            } catch (Throwable $error) {
                $errors[] = $error;
            }
        }

        for ($i = count($this->shutdownCallbacks) - 1; $i >= 0; $i--) {
            try {
                ($this->shutdownCallbacks[$i])();
            } catch (Throwable $error) {
                $errors[] = $error;
            }
        }

        try {
            $this->container->close();
        } catch (Throwable $error) {
            $errors[] = $error;
        }

        if ($dispatcher !== null) {
            try {
                $dispatcher->dispatch(new ApplicationShutdown($this));
            } catch (Throwable $error) {
                $errors[] = $error;
            }
        }

        if ($errors !== []) {
            throw $errors[0];
        }
    }

    private function dispatchEvent(object $event): void
    {
        $dispatcher = $this->resolveEventDispatcher();

        if ($dispatcher !== null) {
            $dispatcher->dispatch($event);
        }
    }

    private function resolveEventDispatcher(): ?EventDispatcherInterface
    {
        $candidates = [
            EventDispatcherInterface::class,
            'Renesans\\Events\\EventDispatcherInterface',
            'Renesans\\Events\\EventDispatcher',
        ];

        foreach ($candidates as $id) {
            if (!$this->container->isRegistered($id)) {
                continue;
            }

            $dispatcher = $this->get($id);

            if (!$dispatcher instanceof EventDispatcherInterface) {
                throw new ApplicationException(
                    'Container service ' . $id . ' must implement ' . EventDispatcherInterface::class,
                );
            }

            return $dispatcher;
        }

        return null;
    }
}
