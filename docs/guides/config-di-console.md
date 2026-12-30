# Конфигурация, DI, Application и консоль

Пакеты: [`renesans/config`](https://github.com/ivlev-dev/renesans/blob/main/packages/config/README.md),
[`renesans/di`](https://github.com/ivlev-dev/renesans/blob/main/packages/di/README.md),
[`renesans/application`](https://github.com/ivlev-dev/renesans/blob/main/packages/application/README.md),
[`renesans/console`](https://github.com/ivlev-dev/renesans/blob/main/packages/console/README.md),
[`renesans/application-bindings`](https://github.com/ivlev-dev/renesans/blob/main/packages/application-bindings/README.md),
[`renesans/logger`](https://github.com/ivlev-dev/renesans/blob/main/packages/logger/README.md).

## Конфигурация и окружение

`Config` хранит массив с dot-нотацией и умеет загружать `config/*.php`. `Env` — типизированная
обёртка над окружением, `Dotenv` — парсер `.env` без зависимостей.

```php
<?php

declare(strict_types=1);

use Renesans\Config\Config;
use Renesans\Config\Dotenv;
use Renesans\Config\Env;

$env = new Env(['APP_ENV' => 'development'])->withFile(__DIR__ . '/.env');
$config = Config::fromDirectory(__DIR__ . '/config', $env);

$driver = $config->get('database.driver', 'sqlite');
$debug = $env->bool('APP_DEBUG', false);

$values = Dotenv::parse("HOST=localhost\nPORT=5432\nDSN=\"postgres://\${HOST}:\$PORT/db\"\n");
```

В подключаемом файле `config/<name>.php` доступна переменная `$env` и он должен возвращать массив:

```php
<?php

declare(strict_types=1);

return [
    'default' => 'sqlite',
    'connections' => [
        'sqlite' => ['driver' => 'sqlite', 'database' => __DIR__ . '/../storage/database.sqlite'],
    ],
];
```

## DI-контейнер

`Container` реализует PSR-11, поддерживает автовайринг, времена жизни `Singleton`/`Scoped`/`Transient`,
асинхронные фабрики (`Future`) и атрибуты `#[Singleton]`, `#[Scoped]`, `#[Transient]`, `#[Inject]`.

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

`Scoped`-сервисы изолированы по корутинам и освобождаются после `withScope()` или завершения
корутины. Объекты, реализующие `DisposableInterface` / `AsyncDisposableInterface`, освобождаются
контейнером в обратном порядке создания. `has()` считает доступным и автовайрингуемый класс, а
`isRegistered()`/`hasDefinition()` — только явно зарегистрированные значения/определения.

## Application

`Application` — точка сборки приложения: читает `.env` и `config/*.php` из `basePath`, создаёт
`Container` и `EventLoop`, регистрирует сервисы и провайдеров.

```php
<?php

declare(strict_types=1);

use Renesans\Application\AbstractServiceProvider;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;

final class AppServiceProvider extends AbstractServiceProvider
{
    public function register(Application $app): void
    {
        $app->getContainer()->value('app.name', $app->config('app.name', 'renesans'));
    }

    public function boot(Application $app): void
    {
    }
}

$app = new Application(__DIR__, new Config([
    'app' => [
        'env' => 'development',
        'providers' => [AppServiceProvider::class],
    ],
]), new Env());

$app->onShutdown(static function (): void {
    error_log('shutdown');
});

$app->boot();
echo $app->get('app.name');
$app->shutdown();
```

Провайдеры регистрируются через `app.providers` или вручную `$app->register(new AppServiceProvider())`.
`Application::boot()` идемпотентен: сначала `register()`, затем `boot()` у всех провайдеров.
`shutdown()` вызывает shutdown-колбэки в обратном порядке и закрывает контейнер.

## Кэш конфигурации

`ConfigCache` (`renesans/config`) компилирует итоговый массив `Config` в JSON-конверт данных
(`format: 2`, реализация payload — base64 от `serialize` с последующим
`unserialize(..., ['allowed_classes' => false])`). Кэш **никогда не подключается** через
`include`/`require` и не исполняется как PHP: файл читается через `file_get_contents()` и
декодируется как JSON. Путь по умолчанию — `storage/cache/config.json`
(`ConfigCache::defaultPath()`); прежний `storage/cache/config.php` (формат 1, PHP) не исполняется и
игнорируется — после обновления его нужно удалить вручную (команда `config:clear` очищает новый
путь).

- Каталог/файл кэша создаются атомарно с правами `0700`/`0600`; при чтении проверяются
  владелец (текущий пользователь) и отсутствие доступа group/others, а symlink отклоняется.
- `load()`/`loadIfFresh()`/`isFresh()` проверяют свежесть по SHA-256 исходников
  `config/*.php` и `.env`/`.env.local` (явный `$envFile` переопределяет кандидатов); изменение
  окружения или конфигов инвалидирует кэш, а `store()`/`compile()` отклоняют
  замыкания/ресурсы/объекты с путём до проблемного ключа.
- Старые PHP-кэши (формат 1, `storage/cache/config.php`) не исполняются и игнорируются: `load()`
  бросает `ConfigException`, `isFresh()` возвращает `false`, `loadIfFresh()` — `null`; пересоберите
  кэш командой `config:cache` (удалить новый `config.json` — `config:clear`; старый `config.php`
  удалите вручную, он больше не используется).
- `ext-posix` требуется для проверки владельца (`posix_geteuid()`). Без расширения кэш отключён
  fail-closed: `store()`/`compile()`/`load()` бросают `ConfigException` с объяснением,
  `isFresh()` возвращает `false`, `loadIfFresh()` — `null` (приложение просто загружает
  конфигурацию из исходников). Для не-POSIX платформ есть явный небезопасный opt-in
  `ConfigCache::allowInsecureMissingPosixFallback(true)` — тогда используется `getmyuid()` и POSIX
  mode bits из `lstat()` (слабее, чем `posix_geteuid()`, и на не-POSIX ФС режимы могут быть
  синтетическими); в production не рекомендуется — устанавливайте `ext-posix`.

```php
<?php

declare(strict_types=1);

use Renesans\Config\ConfigCache;
use Renesans\Config\Env;

$env = new Env();
$cachePath = ConfigCache::defaultPath(__DIR__);
ConfigCache::compile(__DIR__ . '/config', $env, $cachePath);
$config = ConfigCache::loadIfFresh($cachePath, __DIR__ . '/config');
```

## HttpKernel

`HttpKernel` собирает `HttpServer` из секции `http.*` (полные `http.options` для
`HttpServerOptions`, `http.server_options` для `ServerOptions`/TLS, `http.server`/`http.server_factory`
для готового сервера или фабрики, `http.request_scope` для границы request scope; по умолчанию
`ContainerRequestScope` вызывает `Container::withScope()` на каждый HTTP-запрос и HTTP/2-поток) и
обеспечивает graceful shutdown по `SIGTERM`/`SIGINT`:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Application\HttpKernel;
use Renesans\Config\Config;
use Renesans\Http\Message\Response;

$app = new Application(__DIR__, new Config([
    'http' => [
        'address' => '127.0.0.1:8080',
        'handler' => static fn ($request) => new Response(200, ['Content-Type' => 'text/plain'], 'OK'),
        'middleware' => [],
        'options' => ['keep_alive_timeout' => 10.0],
        'shutdown_timeout' => 5.0,
    ],
]));

(new HttpKernel($app))->run();
```

## Логгер

```php
<?php

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Bindings\Logger\LoggerServiceProvider;

$app = new Application(__DIR__, new Config([
    'logging' => [
        'channel' => 'app',
        'level' => 'info',
        'format' => '[{timestamp}] {channel}.{level}: {message}',
        'handlers' => [
            ['stream' => 'stderr', 'level' => 'debug'],
            ['stream' => __DIR__ . '/var/log/app.log', 'level' => 'error'],
        ],
    ],
]));

$app->register(new LoggerServiceProvider());
$app->boot();

$logger = $app->get(LoggerInterface::class);
$logger->info('Пользователь {user} вошёл', ['user' => 'иван']);
```

## Консоль

Команда наследует `AbstractCommand`, описывает аргументы/опции в `configure()` и возвращает код
выхода из `execute()`. `Renesans\Bindings\Console\ConsoleKernel` (из `renesans/application-bindings`) подключает команды
из секции `console.commands`; провайдеры и команды вынесены из доменных пакетов в
`renesans/application-bindings` (`Renesans\Bindings\<Domain>\...`).

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Console\AbstractCommand;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;

final class GreetCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'greet';
    }

    public function description(): string
    {
        return 'Поприветствовать пользователя';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('name', 'Имя', false, 'world'));
        $definition->addOption(new InputOption('uppercase', 'u', InputOption::VALUE_NONE, 'Верхний регистр'));
    }

    public function execute(Input $input, Output $output): int
    {
        $name = (string) $input->getArgument('name');
        $text = 'Hello, ' . $name . '!';
        if ($input->getOption('uppercase') === true) {
            $text = strtoupper($text);
        }
        $output->writeln($text);

        return 0;
    }
}

$app = new Application(__DIR__, new Config([
    'console' => ['commands' => [GreetCommand::class]],
]));

exit((new ConsoleKernel($app))->run());
```

Встроенные команды: `list`, `help`. Глобальные опции: `--help`, `--quiet`, `--verbose`,
`--no-interaction`, `--ansi`, `--no-ansi`. Коды возврата: `0` успех, `2` неизвестная команда или
невалидный ввод, `1` исключение команды. `Application`/`Console` не требуют `ext-pcntl`, а
`ConfigCache` хранит JSON-кэш (`0700`/`0600`, без исполнения PHP), инвалидируется при изменении
`config/*.php` или `.env`/`.env.local` и без `ext-posix` работает fail-closed (явный небезопасный
opt-in `allowInsecureMissingPosixFallback(true)` — только для не-POSIX/разработки); `LineFormatter`
экранирует CR/LF и управляющие символы.
Подробнее — в
[`packages/console/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/console/README.md) и
[`packages/application-bindings/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/application-bindings/README.md).
