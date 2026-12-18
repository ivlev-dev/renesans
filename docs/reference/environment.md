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
| `redis` | `redis:8-alpine` (`--appendonly yes`) | Redis для кэша, сессий, rate-limit, OAuth2/OIDC/WebAuthn/2FA | `redis-cli ping` |
| `qdrant` | `qdrant/qdrant:latest` | Векторная БД (тесты/бенчмарки Qdrant) | проверка в CI |
| `manticore` | `manticoresearch/manticore:latest` | Manticore Search (тесты/бенчмарки) | проверка в CI |

Volumes: `postgres_data`, `mysql_data`, `mongo_data`, `redis_data`, `qdrant_data`, `manticore_data`.
`php` зависит от healthy-статусов postgres/mysql/mongo/redis.

Образ `docker/php/Dockerfile`:

- базовый `php:8.6-cli` (ZTS);
- системные пакеты: git, build-essential, autoconf, libicu-dev, libzip-dev, libpng/libjpeg/libwebp/freetype, libmagickwand-dev и др.;
- расширения: `zip`, `intl`, `exif`, `gd` (freetype/jpeg/webp), `mbstring`, `pcntl`, PIE-установка
  `inotify`, `imagick`, `zstd`, `brotli`, а также встроенные `curl`, `posix`, `openssl`;
- Composer 2 (`/usr/bin/composer`), PIE (`/usr/bin/pie`);
- `docker/php/php.ini` копируется в `/usr/local/etc/php/conf.d/99-renesans.ini`;
- пользователь `app` с UID/GID из build-args `USER_ID`/`GROUP_ID` (по умолчанию 1000).

## Переменные окружения `.env`

`docker-compose.yml` и `.env.example`:

| Переменная | По умолчанию | Назначение |
|------------|--------------|------------|
| `COMPOSER_ALLOW_SUPERUSER` | `1` | Composer в контейнере |
| `POSTGRES_DB` | `renesans` | База PostgreSQL |
| `POSTGRES_USER` | `renesans` | Пользователь PostgreSQL |
| `POSTGRES_PASSWORD` | `renesans` | Пароль PostgreSQL |
| `MYSQL_DATABASE` | `renesans` | База MySQL |
| `MYSQL_USER` | `renesans` | Пользователь MySQL |
| `MYSQL_PASSWORD` | `renesans` | Пароль MySQL |
| `MYSQL_ROOT_PASSWORD` | `renesans` | Root-пароль MySQL |
| `MONGO_USER` | `renesans` | Root-пользователь MongoDB |
| `MONGO_PASSWORD` | `renesans` | Пароль MongoDB |
| `MONGO_DATABASE` | `renesans_test` | База MongoDB |
| `LOCAL_UID` / `LOCAL_GID` | `id -u` / `id -g` из Makefile | UID/GID пользователя `app` в образе |

Адреса сервисов внутри контейнера `php`: `postgres:5432`, `mysql:3306`, `mongo:27017`,
`redis:6379`, `qdrant:6333`, `manticore:9306` (SQL) и `9308` (HTTP API).

## Переменные окружения skeleton

Полный шаблон — `skeleton/.env.example`; переменные читаются `skeleton/config/*.php` и `skeleton/bootstrap.php`.

| Переменная | По умолчанию | Назначение |
|------------|--------------|------------|
| `APP_NAME` | `Renesans Skeleton` | Имя приложения |
| `APP_ENV` | `development` | Окружение (`production`/`development`/`testing`; `production` включает `Secure` cookie) |
| `APP_DEBUG` | `true` | Флаг отладки |
| `APP_URL` | `http://localhost:8080` | Базовый URL для ссылок в письмах и origin WebAuthn |
| `HTTP_ADDRESS` | `127.0.0.1:8080` | Адрес HTTP-сервера |
| `DB_CONNECTION` | `sqlite` | Имя соединения из `config/database.php` |
| `DB_DATABASE` | `storage/database.sqlite` | Путь к файлу SQLite |
| `LOG_CHANNEL` | `app` | Канал логгера |
| `LOG_LEVEL` | `debug` | Минимальный уровень логирования |
| `LOG_STREAM` | `stderr` | Поток/файл логов (`stderr`, `stdout` или путь) |
| `MIGRATIONS_TABLE` | `migrations` | Таблица журнала миграций |
| `MAIL_MAILER` | `log` | Транспорт почты: `log`, `memory` или `smtp` |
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
  `REDIS_PASSWORD`, `REDIS_DB` (для тестов OAuth2/OIDC/WebAuthn — `15`).
- PostgreSQL/MySQL/MongoDB-тесты используют параметры подключения из конфигурации тестов/сервисов
  (`postgres`, `mysql`, `mongo`, пользователь/пароль из `.env`).
- Benchmark-контейнер (`benchmarks/docker-compose.yml`): образ `renesans/benchmarks:8.6`,
  сети `bench` и внешняя `renesans_renesans`; build-arg `INSTALL_OPENSWOOLE` (`1` по умолчанию,
  `0` — исключить OpenSwoole). PHP-настройки образа: `memory_limit=-1`, OPcache CLI с tracing JIT
  128M, `error_reporting=E_ALL`.

## Конфигурационные ключи приложения

| Ключ | Где используется |
|------|------------------|
| `app.env`, `app.name`, `app.providers` | `Application`, окружение, провайдеры |
| `http.address`, `http.handler`, `http.middleware`, `http.error_handler`, `http.options`, `http.shutdown_timeout` | `HttpKernel` (`HttpServer`, `HttpServerOptions`) |
| `console.commands` | `ConsoleKernel` |
| `logging.channel`, `logging.level`, `logging.format`, `logging.handlers` | `LoggerServiceProvider` |
| `cache.default`, `cache.prefix`, `cache.stores.<name>` (`driver`: `memory`/`file`/`redis`) | `CacheServiceProvider` |
| `database.default`, `database.connections.<name>` (`driver`: `sqlite`/`pgsql`/`mysql`, `database`, `host`, `port`, `username`, `password`, `pool`) | `OrmServiceProvider`, драйверы |
| `migrations.paths`, `migrations.table`, `migrations.lock_key` | `MigrationServiceProvider` |
| `orm.classes`, `orm.xml_mappings` | `OrmServiceProvider` |
| `redis.connections.<name>`, `redis.<name>` | `CacheServiceProvider`/Redis |
