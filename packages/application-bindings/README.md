# renesans/application-bindings

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Интеграционный пакет верхнего уровня: сервис-провайдеры и консольные команды, связывающие предметные пакеты Renesans с [`Application`](../application/README.md) и [`Console`](../console/README.md). Доменные пакеты не зависят от `renesans/application` и `renesans/console`; все такие зависимости собраны здесь.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/application-bindings":"0.1.0"}}}'
composer require renesans/application-bindings:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Пакет требует PHP `^8.6`, `ext-openssl`, PSR-интерфейсы (`psr/cache`, `psr/event-dispatcher`, `psr/http-client`, `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `psr/log`, `psr/simple-cache`), `renesans/application`, `renesans/console` и предметные пакеты, провайдеры/команды которых он поставляет. Расширение `ext-pcntl` опционально (`suggest`), `renesans/auth-storage-rate-limit` и драйверы БД (`renesans/database-mysql|postgres|sqlite`) — опциональные интеграции (`suggest`).

## Состав

### ServiceProvider-ы

- `Renesans\Bindings\Cache\CacheServiceProvider`
- `Renesans\Bindings\Logger\LoggerServiceProvider`
- `Renesans\Bindings\Migrations\MigrationServiceProvider`
- `Renesans\Bindings\Orm\OrmServiceProvider` (алиас `Renesans\Bindings\Orm\Provider\OrmServiceProvider`)
- `Renesans\Bindings\Queue\QueueServiceProvider`
- `Renesans\Bindings\Scheduler\SchedulerServiceProvider`
- `Renesans\Bindings\Csrf\CsrfServiceProvider`
- `Renesans\Bindings\Events\EventServiceProvider`
- `Renesans\Bindings\Features\FeaturesServiceProvider`
- `Renesans\Bindings\Filesystem\FilesystemServiceProvider`
- `Renesans\Bindings\Mailer\MailerServiceProvider`
- `Renesans\Bindings\Observability\ObservabilityServiceProvider`
- `Renesans\Bindings\RateLimit\RateLimitServiceProvider`
- `Renesans\Bindings\Security\SecurityServiceProvider`
- `Renesans\Bindings\Session\SessionServiceProvider`
- `Renesans\Bindings\Webhooks\WebhooksServiceProvider`
- `Renesans\Bindings\WebSocket\WebSocketServiceProvider`

### Консоль и команды

- `Renesans\Bindings\Console\ConsoleKernel`
- `Renesans\Bindings\Console\Command\{AboutCommand, RouteListCommand, MakeCommandCommand, MakeControllerCommand, MakeMiddlewareCommand, MakeProviderCommand, MakeRequestCommand, MakeTestCommand}`
- `Renesans\Bindings\Console\Generator\AbstractGeneratorCommand`
- `Renesans\Bindings\Migrations\Command\*` (`migrate*`, `db:seed`, `migrate:seed`, `make:migration`, `make:seeder`)
- `Renesans\Bindings\Orm\Command\*` (`schema:create`, `schema:drop`, `make:entity`)
- `Renesans\Bindings\Queue\Command\*` (`queue:work`, `queue:failed`, `queue:retry`, `queue:flush`)
- `Renesans\Bindings\Scheduler\Command\*` (`schedule:run`, `schedule:work`, `schedule:list`)

## Использование

```php
use Renesans\Application\Application;
use Renesans\Bindings\Cache\CacheServiceProvider;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Bindings\Logger\LoggerServiceProvider;

$app = Application::create(__DIR__);
$app->register(new LoggerServiceProvider());
$app->register(new CacheServiceProvider());
$app->boot();

$kernel = new ConsoleKernel($app);
exit($kernel->run($argv));
```

## Rate limit store в production

Провайдер `RateLimitServiceProvider` не допускает неявный `memory`-store по умолчанию в production (`APP_ENV=production` или значение по умолчанию): счётчики такого хранилища локальны для процесса и не ограничивают перебор при нескольких воркерах. Укажите `rate_limit.store` с общим хранилищем (`redis`, `database`, `service`) либо явно подтвердите неявный выбор:

```php
'rate_limit' => [
    'allow_implicit_memory' => true,
    'store' => 'memory',
],
```

Явный `store => 'memory'` и явный `driver => 'memory'` работают без флага. В окружениях `development`/`testing` неявный `memory` разрешён; `allow_implicit_memory => false` запрещает его в любом окружении, а небулево значение приводит к `InvalidRateLimitException`.

## Совместимость

В 0.1.0 провайдеры и команды перенесены из предметных пакетов (`Renesans\Cache\CacheServiceProvider`, `Renesans\Migrations\Command\*`, `Renesans\Console\ConsoleKernel` и т. д.) в namespace `Renesans\Bindings\*`. Для всех перенесённых ServiceProvider-ов (`Renesans\Security\SecurityServiceProvider`, `Renesans\Cache\CacheServiceProvider`, `Renesans\RateLimit\RateLimitServiceProvider`, `Renesans\Webhooks\WebhooksServiceProvider` и др.) сохранены BC-алиасы через `src/aliases.php` (`autoload.files`), поэтому старые FQCN работают при установленном `renesans/application-bindings`. Команды и `ConsoleKernel` алиасов не имеют — обновите их импорты и конфигурацию `console.commands`/`app.providers`. Адаптеры рантайма (`HttpServerWorker`/`TcpServerWorker`) перенесены в `renesans/application` (`Renesans\Application\Runtime`).
