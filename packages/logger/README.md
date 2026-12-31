# renesans/logger

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

PSR-3 логгер с каналами, интерполяцией контекста, форматтером строк и потоковыми обработчиками (stderr/stdout/файл), а также сервис-провайдером для `Application`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/logger":"0.1.0"}}}'
composer require renesans/logger:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Renesans\Logger\LineFormatter;
use Renesans\Logger\Logger;
use Renesans\Logger\StreamHandler;

$handler = new StreamHandler('stderr', new LineFormatter('[{timestamp}] {channel}.{level}: {message}'), 'info');
$logger = new Logger('app', [$handler]);

$logger->info('Пользователь {user} вошёл', ['user' => 'иван']);
$logger->debug('Не попадёт в поток из-за minLevel=info');
$logger->withChannel('http')->error('Ошибка {code}', ['code' => 500]);

$handler->close();
```

## Классы

- [`Logger`](src/Logger.php) — реализует `Psr\Log\LoggerInterface`. Конструктор `new Logger(string $channel = 'app', array $handlers = [])`. Пустой канал и обработчики не типа `HandlerInterface` отклоняются `InvalidArgumentException`.
- [`LogRecord`](src/LogRecord.php) — запись лога: `DateTimeImmutable $timestamp`, `string $channel`, `string $level` (в нижнем регистре), `string $message`, `array $context`.
- [`FormatterInterface`](src/FormatterInterface.php) — `format(LogRecord $record): string`.
- [`LineFormatter`](src/LineFormatter.php) — формат по умолчанию `'[{timestamp}] {channel}.{level}: {message}'`; поддерживает плейсхолдеры `{timestamp}` (`Y-m-d H:i:s`), `{level}` (в верхнем регистре), `{channel}`, `{message}`, `{context}` (JSON). `getFormat()` возвращает строку формата. В `message`, `channel` и `level` символы CR/LF и ASCII control-символы экранируются (`\r`, `\n`, `\t`, `\xHH`), чтобы пользовательские данные не могли подделывать строки лога; `context` сериализуется в JSON с экранированием.
- [`HandlerInterface`](src/HandlerInterface.php) — `handle(LogRecord $record): void`, `close(): void`.
- [`StreamHandler`](src/StreamHandler.php) — конструктор `new StreamHandler(mixed $stream, ?FormatterInterface $formatter = null, string $minLevel = LogLevel::DEBUG)`. `$stream` — ресурс потока, путь к файлу (открывается лениво в режиме `a`), `'stderr'` или `'stdout'`. Фильтрует записи ниже `minLevel`; внешний ресурс, `STDERR` и `STDOUT` не закрываются в `close()`; собственный файловый дескриптор закрывается. `getFormatter()`, `getMinLevel()`. Запись после `close()` даёт `LoggerException`.
- [`LoggerServiceProvider`](../application-bindings/src/Logger/LoggerServiceProvider.php) — регистрирует singleton `Logger` и псевдоним `Psr\Log\LoggerInterface`.

## Поведение Logger

- Поддерживаются все 8 уровней PSR-3; `log()` нормализует уровень к нижнему регистру и бросает `InvalidArgumentException` для неизвестного уровня.
- Интерполяция: плейсхолдеры `{key}` заменяются значениями из `$context` (`null` → `null`, `bool` → `true`/`false`, `Stringable` → строка, массивы/объекты → JSON с защитой от рекурсии и ограничением объёма разворота общих графов; повторные ссылки на один объект не считаются рекурсией). Замена выполняется за один проход: подставленные значения повторно не интерполируются. В `LogRecord::$context` остаётся исходный контекст.
- Маскирование секретов: при сериализации контекста в JSON (и при интерполяции плейсхолдеров) значения ключей `password`, `passwd`, `passphrase`, `secret`, `token` (`access_token`, `refresh_token`, ...), `authorization`, `cookie`, `credential`, `api_key`/`apikey`, `private_key`, `*_key`, `jwt`, `bearer`, `pin`, `cvv` и т.п. рекурсивно заменяются на `[REDACTED]` без учёта регистра; обычные поля вроде `user`, `path`, `monkey`, `key_id` не маскируются.
- `withChannel(string $channel): self` создаёт новый логгер с тем же набором обработчиков; `getChannel()`, `getHandlers()`.
- Исключения обработчиков (например, `StreamHandler`) изолируются: ошибка одного обработчика не прерывает остальные и не пробрасывается в код приложения. [`LoggerException`](src/Exception/LoggerException.php) используется при ошибках потока/закрытого обработчика.

## Конфигурация сервис-провайдера

```php
<?php

declare(strict_types=1);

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
            ['stream' => __DIR__ . '/var/log/app.log', 'level' => 'error', 'format' => '{channel}:{level}:{message}:{context}'],
        ],
    ],
]), new \Renesans\Config\Env());

$app->register(new LoggerServiceProvider());
$app->boot();
$logger = $app->get(\Psr\Log\LoggerInterface::class);
```

Ключи `logging.*`:

| Ключ | По умолчанию | Описание |
|------|--------------|----------|
| `logging.channel` | `app` | Непустая строка канала. |
| `logging.level` | `debug` | Минимальный уровень по умолчанию. |
| `logging.format` | `LineFormatter::DEFAULT_FORMAT` | Формат строки. |
| `logging.handlers` | `[]` | Массив обработчиков; если пуст — один `StreamHandler` на `stderr` с уровнем и форматом выше. Каждый элемент: `stream` (строка или ресурс, по умолчанию `stderr`), `level`, `format`. |

Некорректная конфигурация даёт `LoggerException`. При `Application::shutdown()` все обработчики, созданные провайдером, закрываются.

## Интеграция

Зависит от `renesans/application`, `renesans/config`, `renesans/di`. Подключается как сервис-провайдер в `app.providers` или вручную через `Application::register()`.

## Тесты

```bash
make test ARGS="--testsuite=Logger"
docker compose exec -T php ./vendor/bin/phpunit packages/logger/tests
```
