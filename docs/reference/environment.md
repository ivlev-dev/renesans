# Справочник окружения

## Docker-сервисы (`docker-compose.yml`)

Проект Compose: `renesans`; сеть `renesans` (bridge). Порты сервисов наружу не публикуются —
доступ только из сети `renesans` по именам сервисов.

| Сервис | Образ | Назначение | Healthcheck |
|--------|-------|------------|-------------|
| `php` | `renesans/php:8.6` (сборка `docker/php/Dockerfile`) | Рабочее окружение `/app`, `sleep infinity`, монтирует корень репозитория | — |
| `postgres` | `postgres:18-alpine` | PostgreSQL для тестов и бенчмарков | `pg_isready` |
| `mysql` | `mysql:8.4` | MySQL для тестов и бенчмарков | `mysqladmin ping` |
| `mongo` | `mongo:8.0` | MongoDB | `mongosh` ping |
| `redis` | `redis:8-alpine` (`--appendonly yes`, `--requirepass "$REDIS_PASSWORD"`) | Redis для кэша, сессий, rate-limit, OAuth2/OIDC/WebAuthn/2FA | `redis-cli ping` (с `REDISCLI_AUTH`) |
| `qdrant` | `qdrant/qdrant:v1.20.4` | Векторная БД (тесты/бенчмарки Qdrant) | TCP `127.0.0.1:6333` (`/dev/tcp`) |
| `manticore` | `manticoresearch/manticore:32.1.3` | Manticore Search (тесты/бенчмарки) | TCP `127.0.0.1:9306` и `9308` (`/dev/tcp`) |

Volumes: `postgres_data`, `mysql_data`, `mongo_data`, `redis_data`, `qdrant_data`, `manticore_data`.
`php` зависит от healthy-статусов `postgres`, `mysql`, `mongo`, `redis`, `qdrant` и `manticore`.
Расширение `ext-pcntl` установлено в образе (для `Runtime`, `queue:work`, `schedule:work`,
`HttpKernel::run()`), но в пакетах `console`/`application`/`event-loop` оно опционально
(`suggest`): без него ядро работает, а обработчики сигналов/`onSignal()` недоступны.
Все сервисы имеют healthcheck в `docker-compose.yml`; `docker compose up --wait` ждёт их готовности.

Образ `docker/php/Dockerfile`:

- базовый `php:8.6-cli` (CLI NTS);
- системные пакеты: git, build-essential, autoconf, libicu-dev, libzip-dev, libpng/libjpeg/libwebp/freetype, libmagickwand-dev и др.;
- расширения: `zip`, `intl`, `exif`, `gd` (freetype/jpeg/webp), `mbstring`, `pcntl`, PIE-установка
  `inotify`, `imagick`, `zstd`, `brotli`, `pcov` (для coverage, по умолчанию выключен), а также
  встроенные `curl`, `posix`, `openssl` (`ext-posix` нужен для проверки владельца `ConfigCache`;
  без него кэш конфигурации fail-closed);
- Composer 2 (`/usr/bin/composer`), PIE (`/usr/bin/pie`);
- `docker/php/php.ini` копируется в `/usr/local/etc/php/conf.d/99-renesans.ini`;
- пользователь `app` с UID/GID из build-args `USER_ID`/`GROUP_ID` (по умолчанию 1000).

## Переменные окружения `.env`

`docker-compose.yml` и `.env.example` (корневой `.env` не коммитится; скопируйте `.env.example`):

| Переменная | По умолчанию | Назначение |
|------------|--------------|------------|
| `COMPOSER_ALLOW_SUPERUSER` | `1` | Composer в контейнере |
| `POSTGRES_DB` | `renesans` | База PostgreSQL |
| `POSTGRES_USER` | `renesans` | Пользователь PostgreSQL |
| `POSTGRES_PASSWORD` | **обязательна** (`${POSTGRES_PASSWORD:?}`) | Пароль PostgreSQL |
| `MYSQL_DATABASE` | `renesans` | База MySQL |
| `MYSQL_USER` | `renesans` | Пользователь MySQL |
| `MYSQL_PASSWORD` | **обязательна** (`${MYSQL_PASSWORD:?}`) | Пароль MySQL |
| `MYSQL_ROOT_PASSWORD` | **обязательна** (`${MYSQL_ROOT_PASSWORD:?}`) | Root-пароль MySQL |
| `MONGO_USER` | `renesans` | Root-пользователь MongoDB |
| `MONGO_PASSWORD` | **обязательна** (`${MONGO_PASSWORD:?}`) | Пароль MongoDB |
| `MONGO_DATABASE` | `renesans_test` | База MongoDB |
| `REDIS_PASSWORD` | **обязательна** (`${REDIS_PASSWORD:?}`) | Пароль Redis AUTH (`requirepass`) |
| `REDIS_DB` | `15` | Номер БД Redis по умолчанию |
| `LOCAL_UID` / `LOCAL_GID` | `id -u` / `id -g` из Makefile | UID/GID пользователя `app` в образе |

Для каждого обязательного пароля сгенерируйте отдельное значение `openssl rand -hex 32`
(например, скриптом из шапки `.env.example`); пустое или отсутствующее значение приводит к
ошибке `docker compose` на этапе подстановки `${VAR:?}`. В CI jobs `tests` и `thresholds-check`
создают `.env` из `.env.example` и подставляют случайные пароли тем же способом, не логируя их.

Адреса сервисов внутри контейнера `php`: `postgres:5432`, `mysql:3306`, `mongo:27017`,
`redis:6379`, `qdrant:6333`, `manticore:9306` (SQL) и `9308` (HTTP API).

## Переменные окружения skeleton

Полный шаблон — `skeleton/.env.example`; переменные читаются `skeleton/config/*.php` и `skeleton/bootstrap.php`.

| Переменная | По умолчанию | Назначение |
|------------|--------------|------------|
| `APP_NAME` | `Renesans Skeleton` | Имя приложения |
| `APP_ENV` | `production` | Окружение (`production`/`development`/`testing`; `production` включает `Secure` cookie; `.env.example` явно задаёт `development`) |
| `APP_DEBUG` | `false` | Флаг отладки (`.env.example` явно задаёт `true`) |
| `APP_URL` | `http://localhost:8080` | Базовый URL для ссылок в письмах и origin WebAuthn |
| `APP_KEY` | не задан (2FA/токены fail-closed) | Секрет шифрования at rest (`DatabaseTwoFactorStore`/`RedisTwoFactorStore`, а также callbacks шифрования `DatabaseTokenStore`, ≥32 символа); читается из окружения и не кэшируется в `ConfigCache`; сгенерировать: `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"` |
| `HTTP_ADDRESS` | `127.0.0.1:8080` | Адрес HTTP-сервера |
| `DB_CONNECTION` | `sqlite` | Имя соединения из `config/database.php` |
| `DB_DATABASE` | `storage/database.sqlite` | Путь к файлу SQLite |
| `LOG_CHANNEL` | `app` | Канал логгера |
| `LOG_LEVEL` | `debug` | Минимальный уровень логирования |
| `LOG_STREAM` | `stderr` | Поток/файл логов (`stderr`, `stdout` или путь) |
| `MIGRATIONS_TABLE` | `migrations` | Таблица журнала миграций |
| `MAIL_MAILER` | `smtp` в production, `memory` иначе | Транспорт почты: `memory`, `smtp`, `null` или `log` (только локальная отладка: логирует токены) |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `no-reply@example.com`, `APP_NAME` | Отправитель писем |
| `MAIL_LOG_LEVEL`, `MAIL_LOG_MAX_BODY_BYTES` | `info`, без ограничения | Настройки `LogTransport` |
| `MAIL_HOST`, `MAIL_PORT` | `127.0.0.1`, `2525` | SMTP-хост и порт |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | пусто | SMTP AUTH (для `smtp`-транспорта) |
| `MAIL_ENCRYPTION`, `MAIL_TIMEOUT` | `none`, `10` | `none`/`starttls`/`tls` и таймаут SMTP (секунды) |
| `SESSION_PATH` | `storage/sessions` | Каталог файловых сессий |
| `SESSION_COOKIE` | `renesans_session` | Имя cookie сессии |
| `SESSION_SECURE` | `false` в dev, `true` в production | Принудительный `Secure` |
| `SESSION_COOKIE_LIFETIME`, `SESSION_IDLE_TIMEOUT`, `SESSION_ABSOLUTE_TIMEOUT` | `0`, `1800`, `86400` | Время жизни cookie/сессии |
| `SESSION_SAME_SITE`, `SESSION_GC_PROBABILITY`, `SESSION_ID_BYTES` | `lax`, `2`, `32` | Атрибуты cookie и GC |
| `AUTH_ARGON2_MEMORY`, `AUTH_ARGON2_TIME`, `AUTH_ARGON2_THREADS` | `65536`, `4`, `2` | Параметры Argon2id |
| `AUTH_PASSWORD_*` | `MIN_LENGTH=8`, `MAX_LENGTH=128`, `REQUIRE_UPPERCASE=true`, `REQUIRE_LOWERCASE=true`, `REQUIRE_DIGIT=true`, `REQUIRE_SYMBOL=false`, `FORBID_WHITESPACE=false` | Политика паролей |
| `AUTH_REMEMBER_COOKIE`, `AUTH_REMEMBER_LIFETIME` | `renesans_remember`, `2592000` | Remember-me |
| `AUTH_API_TOKEN_PREFIX` | `rnsp_` | Префикс API-токенов |
| `AUTH_PASSWORD_RESET_TTL`, `AUTH_EMAIL_VERIFICATION_TTL` | `3600`, `86400` | TTL токенов сброса/подтверждения email |
| `AUTH_TWO_FACTOR_ISSUER`, `AUTH_TWO_FACTOR_WINDOW` | `APP_NAME`, `1` | TOTP issuer и окно шагов |
| `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME`, `WEBAUTHN_ORIGIN` | `localhost`, `APP_NAME`, `APP_URL` | Параметры WebAuthn (`WEBAUTHN_ORIGIN` — список origin через запятую) |

## Переменные тестов и бенчмарков

- Redis-тесты и хранилища: `REDIS_HOST` (по умолчанию `redis`), `REDIS_PORT` (`6379`),
  обязательный `REDIS_PASSWORD` (Redis работает с `requirepass`/AUTH), `REDIS_DB` (`15`).
- PostgreSQL/MySQL/MongoDB-тесты используют параметры подключения из конфигурации тестов/сервисов
  (`postgres`, `mysql`, `mongo`, пользователь/пароль из `.env`).
- Benchmark-скрипты `benchmarks/bin/packages/*.php` читают `POSTGRES_*`, `MYSQL_*`, `MONGO_*`,
  `REDIS_*` из окружения без встроенных fallback-паролей: при отсутствии обязательной переменной
  или недоступности сервиса соответствующие сценарии помечаются `skipped` с понятной причиной,
  а сценарии без сервисов (SQLite, in-memory, файловые) продолжают выполняться.
- Тестовый readiness/skip-контракт (`Renesans\Testing\ServiceAvailability`):
  `RENESANS_TEST_REQUIRE_SERVICES=1|all|<список>` — запретить skip сервисных тестов (CI),
  `RENESANS_TEST_SKIP_SERVICES=1|all|<список>` — принудительно пропустить,
  `RENESANS_REQUIRE_EXTENSIONS=1` — требовать расширения окружения (`tests/EnvironmentTest.php`),
  `CI=true` включает строгий режим окружения. Endpoint-ы сервисов задаются `REDIS_HOST/PORT/DB`,
  `QDRANT_URL`, `MANTICORE_URL`, `POSTGRES_*`, `MYSQL_*`, `MONGO_*`.
- Benchmark-контейнер (`benchmarks/docker-compose.yml`): образ `renesans/benchmarks:8.6`,
  сети `bench` и внешняя `renesans_renesans`; получает переменные из корневого `.env` через
  `env_file: ../.env` (включая пароли БД/Redis и `REDIS_DB`); build-arg `INSTALL_OPENSWOOLE`
  (`1` по умолчанию, `0` — исключить OpenSwoole). PHP-настройки образа: `memory_limit=-1`,
  OPcache CLI с tracing JIT 128M, `error_reporting=E_ALL`. Перед запуском бенчмарков поднимите
  корневой стек `docker compose up -d --wait` (сервисы должны быть healthy).

## Конфигурационные ключи приложения

| Ключ | Где используется |
|------|------------------|
| `app.env`, `app.name`, `app.providers` | `Application`, окружение, провайдеры |
| `http.address`, `http.handler`, `http.middleware`, `http.error_handler`, `http.options`, `http.server_options`, `http.server`, `http.server_factory`, `http.request_scope`, `http.shutdown_timeout` | `HttpKernel` (`HttpServer`, `HttpServerOptions`, `ServerOptions`, `RequestScopeInterface`) |
| `console.commands` | `ConsoleKernel` |
| `logging.channel`, `logging.level`, `logging.format`, `logging.handlers` | `LoggerServiceProvider` |
| `cache.default`, `cache.prefix`, `cache.stores.<name>` (`driver`: `memory`/`file`/`redis`) | `CacheServiceProvider` |
| `database.default`, `database.connections.<name>` (`driver`: `sqlite`/`pgsql`/`mysql`, `database`, `host`, `port`, `username`, `password`, `pool`) | `OrmServiceProvider`, драйверы |
| `migrations.paths`, `migrations.table`, `migrations.lock_key` | `MigrationServiceProvider` |
| `orm.classes`, `orm.xml_mappings` | `OrmServiceProvider` |
| `redis.connections.<name>`, `redis.<name>` | `CacheServiceProvider`/Redis |

## Ключи конфигурации провайдеров (сводка)

Помимо базовых `app`, `http`, `database`, `cache`, `logging`, `migrations`, `orm` и `redis`,
ServiceProvider'ы из `renesans/application-bindings` (`Renesans\Bindings\<Domain>`) читают
следующие секции:

| Секция | Провайдер | Назначение |
|--------|-----------|------------|
| `session` (`driver`/`store`, `cookie`, `lifetime`, ...) | `SessionServiceProvider` | Файловые/Redis/in-memory сессии, middleware, параметры cookie |
| `csrf` | `CsrfServiceProvider` | Токен, исключения путей, обработчик `403` |
| `security` | `SecurityServiceProvider` | CSP (`strict`/`default`/строка/массив), Permissions-Policy, HSTS, заголовки, `trusted_proxies` |
| `rate_limit` / `rate_limits` (fallback `auth.rate_limits`) | `RateLimitServiceProvider` | Хранилище (`memory`/`redis`/`database`), правила, ключи, `on_exceeded`; неявный `memory` в production запрещён (нужен общий store или явный `allow_implicit_memory: true`) |
| `events` | `EventServiceProvider` | `listeners` (callable/класс/сервис/`[listener, priority]`), `subscribers` |
| `queue` | `QueueServiceProvider` | `default`, `connections.*` (`memory`/`redis`/`database`), `worker`, команды `queue:*` |
| `scheduler` | `SchedulerServiceProvider` | `timezone`, `store` (`memory`/`redis`), `tasks`, `lock_ttl_seconds`, таймаут задач `taskTimeoutSeconds=300` (в `SchedulerOptions`/`runDue`), команды `schedule:*` |
| `observability` | `ObservabilityServiceProvider` | Health-чеки, метрики, tracing/OTLP, access log, `instrumentation.<database|queue|http_client|redis>` |
| `mailer` (совместимо с `mail`) | `MailerServiceProvider` | Транспорт (`smtp`/`log`/`memory`/`null`), TLS/AUTH (SMTP `AUTH` без TLS запрещён по умолчанию; `allowInsecureAuth` в `SmtpOptions` — только явный dev opt-in), DKIM, шаблоны, уведомления/каналы |
| `filesystem` | `FilesystemServiceProvider` | Диски `local`/`s3`/`minio`, URL signing, алиасы, `UploadManager` |
| `websocket` | `WebSocketServiceProvider` | `allowedOrigins`, лимиты, TLS, фабрика клиентов, параметры сервера |
| `features` | `FeaturesServiceProvider` | Драйвер хранилища (`array`/`memory`/`json_file`/`redis`/`database`), префикс/TTL/кеш, `audit` |
| `webhooks` | `WebhooksServiceProvider` | Хранилище подписок/DLQ, endpoints, HTTP-клиент, SSRF-политика, retry/delivery-политики, `clock`/`sleeper` |
| `validation` | `ValidationFactory` (вручную/в DI) | `connection`, `driver`, `presence_checker`, `translator`, `reflection` |

Полные сигнатуры и примеры — в `README.md` соответствующих пакетов и гайдах `docs/guides/`.
