# Dependency injection

The DI container is coroutine-safe, PSR-11 compatible, and supports autowiring, lifetimes,
factory closures, attributes, coroutine-scoped services and disposal.

## Binding and autowiring

```php
<?php

declare(strict_types=1);

use Renesans\DI\Attribute\Inject;
use Renesans\DI\Container;
use Renesans\DI\Lifetime;

interface Clock
{
    public function now(): int;
}

final class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}

final class Greeter
{
    public function __construct(
        #[Inject(Clock::class)] private readonly Clock $clock,
    ) {
    }

    public function greet(): string
    {
        return 'now=' . $this->clock->now();
    }
}

$container = new Container();
$container->bind(Clock::class, SystemClock::class, Lifetime::Singleton);
$container->singleton('config', static fn (): array => ['debug' => true]);
$container->factory('request_id', static fn (): string => bin2hex(random_bytes(8)), Lifetime::Scoped);

echo $container->get(Greeter::class)->greet() . "\n";
```

`Container` resolves constructor dependencies recursively (autowiring), including union/intersection
handling where unambiguous; `#[Inject]` overrides a parameter's service id. Factories may return
`Future` and are awaited in coroutine context.

## Lifetimes and scopes

`Renesans\DI\Lifetime`:

- `Singleton` — one instance for the container lifetime;
- `Scoped` — one instance per scope/coroutine; isolated between concurrent coroutines;
- `Transient` — new instance on each resolution (default for autowired classes).

Scoped services are released after `Container::withScope()` or when the coroutine ends. `Application`
and `HttpKernel` use `ContainerRequestScope` (by default) to run each HTTP request/HTTP/2 stream in
`Container::withScope()`, so request-scoped objects do not leak across requests.

`DisposableInterface` / `AsyncDisposableInterface` objects are disposed in reverse creation order by
`Container::close()` / `Application::shutdown()`.

## Attributes

- `#[Singleton]`, `#[Scoped]`, `#[Transient]` on classes declare their lifetime;
- `#[Inject(ServiceId::class)]` on constructor parameters (or properties) selects an explicit service.

## Application providers

```php
use Renesans\Application\AbstractServiceProvider;
use Renesans\Application\Application;

final class AppServiceProvider extends AbstractServiceProvider
{
    public function register(Application $app): void
    {
        $app->getContainer()->singleton('app.name', static fn (): string => 'my-app');
    }

    public function boot(Application $app): void
    {
        // route registration, listeners, warm-up
    }
}
```

Providers are registered via `app.providers` or `$app->register(new AppServiceProvider())`.
`boot()` calls `register()` for all providers first, then `boot()`. Package providers are lazy: if
not registered in `app.providers` and not requested from the container, they do not affect the app.

## Limits

- `has()` considers autowirable classes available; `isRegistered()`/`hasDefinition()` only report
  explicitly registered definitions/values.
- Circular constructor dependencies are not resolved automatically — break cycles with a factory or
  setter/lazy service.
- Scoped state requires running inside `withScope()`/coroutine; outside coroutines scoped behaves
  like a single root scope.
- There is no compiled container/AOT warm-up; reflection metadata can be cached with
  `Renesans\Reflection\ReflectionCache` where supported by packages.

See also: [Configuration](../guides/config-di-console.md) (Russian), [Skeleton](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md).
