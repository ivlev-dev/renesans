# renesans/config

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Конфигурация с dot-нотацией и загрузкой PHP-файлов, а также окружение процесса и парсер `.env` без внешних зависимостей.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/config":"0.1.0"}}}'
composer require renesans/config:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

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

$dotenvValues = Dotenv::parse(<<<'ENV'
HOST=localhost
PORT=5432
DSN="postgres://${HOST}:$PORT/db"
ENV);
```

## Config

[`Config`](src/Config.php) — неизменяемый снимок массива конфигурации (кроме `set()`):

- `new Config(array $values = [])`, `Config::fromArray(array $values)`.
- `Config::fromDirectory(string $directory, ?Env $env = null)`: загружает все `*.php` из каталога (сортировка по имени). Имя файла без расширения становится ключом верхнего уровня, файл должен возвращать `array`. Внутри подключаемого файла доступна переменная `$env` (`?Env`).
- `Config::fromFile(string $path, ?Env $env = null)`: массив, возвращённый файлом, без обёртки именем файла.
- `get(string $key, mixed $default = null)`: пустой ключ возвращает весь массив; `a.b.c` обходит вложенные массивы; если точное значение с точкой уже есть как ключ на текущем уровне, оно имеет приоритет (например, `'a.b'` в корне). Индексы списков доступны как `list.1`.
- `has(string $key): bool` — учитывает `null`-значения (`has()` истинно для существующего `null`).
- `set(string $key, mixed $value): void` — создаёт промежуточные массивы; пустой ключ запрещён.
- `with(string $key, mixed $value): self` — возвращает копию с изменённым значением.
- `all(): array`.

Ошибки отсутствующего каталога/файла, не-массива или невалидного формата — `Renesans\Config\Exception\ConfigException`.

## Env

[`Env`](src/Env.php) хранит переменные окружения как строки:

- `new Env(array $values = [])` — значения приводятся к строкам: `bool` → `'1'`/`'0'`, числа → строки; `null` и массивы игнорируются.
- `Env::fromGlobals()` — объединяет `getenv()`, затем `$_SERVER`, затем `$_ENV` (более поздние источники переопределяют).
- `withFile(string $path, bool $override = false): self` и `with(array $values, bool $override = false): self` — возвращают новый объект; по умолчанию существующие значения не перезаписываются. Отсутствие файла — `EnvNotFoundException`.
- `get(string $name, ?string $default = null): ?string`, `has()`, `require(string $name): string` (бросает `EnvNotFoundException`).
- `bool(string $name, bool $default = false)`: `true/1/yes/on` и `false/0/no/off` без учёта регистра; прочее — `default`.
- `int(string $name, int $default = 0)` и `float(string $name, float $default = 0.0)`: невалидные значения возвращают `default`.
- `all(): array`, `applyToProcess(): void` — записывает значения в `$_ENV`, `$_SERVER` и через `putenv()`.
- `beginAccessTracking()`, `endAccessTracking()`, `accessedKeys()`, `accessedAll()`, `snapshot()` — внутренний учёт обращений конфигурации к `$env` (get/has/require/bool/int/float/all) для отпечатка `ConfigCache`; `snapshot()` возвращает значения без отметки `all()`.

## Dotenv

[`Dotenv`](src/Dotenv.php) — статический парсер файлов `.env`:

- `Dotenv::parse(string $contents): array<string, string>`, `Dotenv::parseFile(string $path): array`.
- Поддерживает комментарии `#`, префикс `export`, значения в `'одинарных'` и `"двойных"` кавычках, экранирование в двойных (`\n`, `\r`, `\t`, `\"`, `\\`, `\$`), инлайн-комментарии для значений без кавычек (только после пробела).
- Интерполяция `$VAR` и `${VAR}` в неэкранированных значениях и двойных кавычках использует только ранее объявленные в этом файле переменные; в одинарных кавычках интерполяции нет. Неизвестные переменные остаются как есть.
- Дубликаты ключей: побеждает последнее значение. Невалидные строки и ключи — `ConfigException`.

## Кэш конфигурации

[`ConfigCache`](src/ConfigCache.php) компилирует итоговый массив `Config` в JSON-файл данных (не PHP), чтобы не перечитывать и не исполнять `config/*.php` при каждом запуске. Кэш никогда не подключается через `include`/`require`: он читается через `file_get_contents()`/JSON-декодирование, а payload — через `unserialize(..., ['allowed_classes' => false])`.

- `ConfigCache::defaultPath(string $basePath): string` — путь по умолчанию `storage/cache/config.json`.
- `ConfigCache::compile(string $configDirectory, ?Env $env, string $cachePath, ?string $envFile = null): array` — загружает каталог (с трассировкой реально запрошенных у `$env` ключей) и записывает кэш вместе с SHA-256+mtime исходников `config/**/*.php`, подключённых через `require`/`include` файлов, `.env`/`.env.local` и отпечатком только релевантных env-переменных: использованных конфигом ключей, `APP_*`/`RENESANS_*` и известных прикладных префиксов (`DB_*`, `MAIL_*`, `CACHE_*`, `QUEUE_*`, `LOG_*`, `SESSION_*`, `AUTH_*`, `REDIS_*`, `WEBAUTHN_*`, `MIGRATIONS_*`, `RATE_LIMIT_*`). Нерелевантные `$_SERVER`/`$_ENV` (например `HTTP_HOST`, `REQUEST_URI`, `PATH`, `SHELL`) в отпечаток не входят, поэтому CLI-сборка и web-загрузка с одинаковыми значимыми переменными остаются свежими.
- `ConfigCache::store(Config $config, string $cachePath, ?array $sources = null): void` и `ConfigCache::storeCompiled(Config $config, string $cachePath, string $configDirectory, ?string $envFile = null, ?Env $env = null): void` — атомарная запись (через временный файл и `rename`) JSON-конверта (`format: 2`) с правами каталога `0700` и файла `0600`; каталог/файл проверяются на владельца текущего пользователя и отсутствие доступа group/others. Каталог внутри `public`/`public_html`/`www`/`htdocs`/`webroot` и symlink-предки отклоняются. В `sources` хранятся также служебные `@env`, `@env_keys`, `@env_all`.
- `ConfigCache::load(string $cachePath): Config` — загрузка `Config` из JSON-кэша; отсутствие/повреждение формата, symlink, чужие права (`!= 0600`) или владелец — `ConfigException`. Кэш формата 2 от прежних версий без метаданных нового отпечатка остаётся читаемым через `load()`, но считается устаревшим для `isFresh()`/`loadIfFresh()` и пересобирается командой `config:cache`.
- `ConfigCache::loadIfFresh(string $cachePath, string $configDirectory, ?string $envFile = null, ?Env $env = null): ?Config` — загрузка только если кэш валиден (JSON/права/владелец) и не изменились конфигурационные/подключённые файлы (содержимое и mtime), `.env`/`.env.local` (содержимое и mtime) и отпечаток релевантного окружения (по умолчанию `.env` в родительском каталоге `config/` + значимые/используемые переменные процесса, либо явный `$env`); иначе `null`.
- `ConfigCache::isFresh(string $cachePath, string $configDirectory, ?string $envFile = null, ?Env $env = null): bool`, `exists(string $cachePath): bool`, `clear(string $cachePath): bool` — проверка свежести, наличия и удаление кэша; смена `APP_ENV`/значимых переменных не смешивает dev/prod и старые/новые окружения.

Замыкания, ресурсы и любые объекты сериализовать нельзя: `store()`/`compile()` бросают `ConfigException` с путём до проблемного ключа (например, `app.factory`). При загрузке payload декодируется через `unserialize(..., ['allowed_classes' => false])` и дополнительную проверку отсутствия объектов. Кэш создаётся с правами `0700` (каталог) и `0600` (файл); при чтении файл-симлинк, файл с правами group/others или владельцем, отличным от текущего пользователя, отклоняется. Старые PHP-кэши формата 1 не исполняются и игнорируются (`load()` — `ConfigException`, `isFresh()` — `false`, `loadIfFresh()` — `null`) — пересоберите кэш. Изменения `.env`/`.env.local`, вложенных/подключаемых config-файлов (содержимое или mtime) и релевантного runtime-окружения инвалидируют кэш; нерелевантные переменные окружения/`$_SERVER` не влияют на свежесть.

Проверка владельца требует `ext-posix` (`posix_geteuid()`). Если расширения нет, кэш отключён fail-closed: `store()`/`compile()`/`load()` бросают `ConfigException` с объяснением, `isFresh()` возвращает `false`, `loadIfFresh()` — `null` (приложение просто загружает конфигурацию из исходников). Для не-POSIX платформ возможен явный небезопасный opt-in `ConfigCache::allowInsecureMissingPosixFallback(true)` — тогда используется `getmyuid()` и POSIX mode bits из `lstat()` (слабее, чем `posix_geteuid()`, и на не-POSIX ФС режимы могут быть синтетическими); в production не рекомендуется — устанавливайте `ext-posix`.

## Интеграция

Используется в skeleton-загрузчике (`skeleton/bootstrap.php`) и командах `config:cache`/`config:clear`; `Application` сам `ConfigCache` не вызывает. В `Application` файл `.env` в `basePath` подмешивается к окружению без перезаписи уже существующих переменных, а каталог `config/` загружается автоматически, если готовая `Config` не передана. Skeleton-загрузчик `skeleton/bootstrap.php` проверяет путь `ConfigCache::defaultPath()` через `ConfigCache::loadIfFresh()` и передаёт готовую `Config` в `Application`, если кэш свеж.

## Тесты

```bash
make test ARGS="--testsuite=Config"
docker compose exec -T php ./vendor/bin/phpunit packages/config/tests
```
