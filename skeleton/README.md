# Renesans Skeleton

Рабочий пример приложения на фреймворке Renesans (PHP 8.6, `strict_types=1`): ORM и миграции на SQLite, PSR-3 логгер, HTTP/1.1-сервер, а также полноценный JSON API для аутентификации и управления доступом на пакетах `renesans/auth`, `renesans/auth-rbac`, `renesans/auth-contracts`, `renesans/auth-storage`, `renesans/session`, `renesans/cookie`, `renesans/csrf`, `renesans/rate-limit`, `renesans/two-factor`, `renesans/webauthn`, `renesans/password`, `renesans/mailer`.

Документация фреймворка и гайды (включая [аутентификацию](../docs/guides/auth.md) и
[dev-режим](../docs/guides/dev-mode.md)) — в [`docs/index.md`](../docs/index.md).

## Требования

- PHP 8.6 с расширениями `sqlite3`, `pcntl`, `posix`, `openssl`, `mbstring`, `inotify`, `sodium` (в монорепозитории всё уже есть в контейнере `php`);
- Composer 2;
- для автономного запуска вне монорепозитория — каталог `packages/*` рядом с `skeleton/` (используются path-репозитории).

## Установка и запуск

### Внутри монорепозитория

Корневой `vendor/autoload.php` уже содержит все пакеты `renesans/*`. `skeleton/bootstrap.php` сначала ищет `skeleton/vendor/autoload.php`, затем корневой `vendor/autoload.php`, поэтому дополнительная установка не нужна.

```bash
cp skeleton/.env.example skeleton/.env
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console serve
```

Проверка:

```bash
curl -i http://127.0.0.1:8080/health
```

### Автономно

```bash
cd skeleton
composer install
cp .env.example .env
php bin/console migrate
php bin/console list
```

## Структура

```text
skeleton/
├── bin/console                         # консольная точка входа (ConsoleKernel)
├── bootstrap.php                       # Application + регистрация ServiceProvider'ов
├── config/
│   ├── app.php                         # имя, URL, окружение, debug
│   ├── auth.php                        # пароли, 2FA, WebAuthn, API-токены, rate limits
│   ├── console.php                     # консольные команды
│   ├── csrf.php                        # JSON-обработчик ошибок CSRF для CsrfServiceProvider
│   ├── database.php                    # SQLite/PostgreSQL/MySQL подключения
│   ├── http.php                        # адрес, Router, порядок middleware
│   ├── logging.php                     # PSR-3 логгер
│   ├── mail.php                        # memory/smtp/null/log транспорт
│   ├── migrations.php                  # пути миграций
│   ├── observability.php               # health checks для ObservabilityServiceProvider
│   ├── orm.php                         # классы сущностей
│   ├── security.php                    # CSP/HSTS для SecurityServiceProvider
│   └── session.php                     # файловые сессии, cookie
├── migrations/
│   ├── 20261216000000_create_users_table.php
│   └── 20261216000100_create_auth_tables.php
├── public/index.php                    # HTTP-точка входа (HttpKernel)
├── src/
│   ├── Controller/ApiController.php    # JSON-ответы, разбор JSON/form тела
│   ├── Controller/Auth/*Controller.php # контроллеры auth/API
│   ├── Controller/HealthController.php # health/readiness с реальными проверками
│   ├── Database/UsersTableSchema.php   # DDL users для SQLite/PostgreSQL/MySQL
│   ├── Entity/User.php                 # сущность users + UserInterface
│   ├── Health/*HealthCheck.php         # проверки БД и файлового хранилища
│   ├── Http/Middleware/CsrfFailureHandler.php      # JSON 403 для CSRF
│   ├── Http/Middleware/RateLimitExceededHandler.php # JSON 429 для rate limit
│   ├── Http/Middleware/RequestIdMiddleware.php
│   ├── Provider/AppServiceProvider.php # маршруты, auth/2FA/WebAuthn, доменные сервисы
│   ├── Provider/OrmUserProvider.php    # UserProviderInterface поверх ORM
│   └── Service/AccountMailer.php       # письма подтверждения и сброса пароля
├── storage/                            # SQLite, сессии, логи (игнорируется git)
└── tests/                              # PHPUnit-тесты каркаса и auth/API
```

## Провайдеры и DI

`bootstrap.php` регистрирует переиспользуемые провайдеры пакетов (их `register()` выполняются
`Application::boot()`): `LoggerServiceProvider`, `SessionServiceProvider`,
`SecurityServiceProvider`, `CsrfServiceProvider`, `RateLimitServiceProvider`,
`MailerServiceProvider`, `ObservabilityServiceProvider`, `OrmServiceProvider`,
`MigrationServiceProvider` и `AppServiceProvider`.

Провайдеры собирают сервисы из конфигурации:
- `session` → `FileSessionStore`/`SessionOptions`/`SessionManager`/`SessionMiddleware`;
- `security` → `TrustedProxies`/`ClientIpResolver`/`SecurityHeadersMiddleware` (CSP `strict`, HSTS; trusted proxies по умолчанию берутся из `auth.rate_limits.trusted_proxies`);
- `csrf` → `CsrfOptions`/`CsrfMiddleware` с JSON-обработчиком `App\Http\Middleware\CsrfFailureHandler` из `config/csrf.php`;
- `auth.rate_limits` → `InMemoryRateLimitStore`/`ClientIpKeyResolver`/`RateLimiter`/`RateLimitMiddleware` с JSON-обработчиком `App\Http\Middleware\RateLimitExceededHandler`;
- `mail` → транспорт (`memory`, `smtp`, `null`, `log`) и `Mailer`; `MemoryTransport` дополнительно зарегистрирован singleton'ом;
- `observability.health.checks` → `HealthRegistry` с `DatabaseHealthCheck` и `StorageHealthCheck`;
- `logging`, `orm`, `migrations` → логгер, соединения/`EntityManager`/`SchemaTool` и `Migrator`/консольные команды миграций.

`AppServiceProvider` оставлен для доменных и auth-специфичных сервисов: маршруты, `AccountMailer` и фабрики health-проверок; регистрация auth-стека разнесена по registrar-классам `App\Provider\Auth\*Registrar` (пароли, identity/RBAC, хранилища, сессии/guard'ы, сброс пароля, 2FA, passkeys), а типовое чтение конфигурации и соединения — в `App\Provider\ConfigHelper`. Остальные провайдеры пакетов (`CacheServiceProvider`, `QueueServiceProvider`, `SchedulerServiceProvider`, `EventServiceProvider`, `FeaturesServiceProvider`, `FilesystemServiceProvider`, `WebSocketServiceProvider`) подключаются по мере добавления соответствующих пакетов и секций конфигурации.

## База данных и миграции

Поддерживаются SQLite (по умолчанию), PostgreSQL и MySQL: `DB_CONNECTION=sqlite|pgsql|mysql`
(алиасы `postgres`, `postgresql`, `mariadb`), `DB_HOST`, `DB_PORT`, `DB_DATABASE`,
`DB_USERNAME`, `DB_PASSWORD`. Для SQLite пустой `DB_DATABASE` означает
`skeleton/storage/database.sqlite`; для PostgreSQL/MySQL — базу `renesans` и порты `5432`/`3306`.
В `config/database.php` описаны все три подключения.

Первая миграция создаёт `users` (включая `password_hash`, `roles`, `permissions`,
`email_verified_at`) через `App\Database\UsersTableSchema` с драйвер-специфичным DDL:
SQLite (`INTEGER PRIMARY KEY AUTOINCREMENT`, `TEXT`, внешний `CREATE UNIQUE INDEX`),
PostgreSQL (`SERIAL PRIMARY KEY`, `JSON`, `TIMESTAMP`, `CREATE UNIQUE INDEX`),
MySQL (`INT AUTO_INCREMENT`, `JSON` с expression default, `DATETIME`, inline `UNIQUE KEY`).
Вторая миграция создаёт все таблицы `renesans/auth-storage` через `AuthSchema` с префиксом
`app_` (`app_auth_remember_tokens`, `app_auth_api_tokens`,
`app_auth_password_reset_tokens`, `app_auth_email_verification_tokens`,
`app_two_factor_*`, `app_webauthn_*`, `app_oauth2_*`, `app_oidc_*`,
`app_rate_limit_buckets`), выбирая SQL по драйверу текущего соединения. Обе миграции
идемпотентны и откатываются через `down()` на всех трёх СУБД.

```bash
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console migrate:status
docker compose exec -T php php skeleton/bin/console migrate:rollback
```

Пользователь `App\Entity\User` реализует `Renesans\Auth\UserInterface` (контракт `renesans/auth-contracts`, BC-алиас старого имени): роли по умолчанию `["user"]`, базовые permissions `["profile.view", "api-tokens.manage"]`. `App\Provider\OrmUserProvider` реализует `UserProviderInterface` (`retrieveById`, `retrieveByCredentials` по нормализованному email, `updatePassword`) и дополнительно `findByEmail`. RBAC-схема и `Gate` поставляются пакетом `renesans/auth-rbac` (namespace `Renesans\Auth\Rbac`, для `Gate` — BC-алиас `Renesans\Auth\Gate`); миграция `create_rbac_tables` использует `Renesans\Auth\Rbac\RbacSchema`.

## HTTP и middleware

Порядок middleware задан в `config/http.php` и резолвится `HttpKernel` из DI-контейнера:

1. `RequestIdMiddleware` — `X-Request-Id` и атрибут `request_id`;
2. `SecurityHeadersMiddleware` — CSP (`CspBuilder::strict()`), `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Cross-Origin-Opener-Policy`/`Cross-Origin-Resource-Policy`, удаление `Server`/`X-Powered-By`; `Strict-Transport-Security` только для secure-запросов (с учётом `trustedProxies` из `auth.rate_limits.trusted_proxies`);
3. `SessionMiddleware` — `FileSessionStore` в `SESSION_PATH` (по умолчанию `storage/sessions`), cookie `HttpOnly`, `SameSite=Lax`, `Secure` в production;
4. `RateLimitMiddleware` — `InMemoryRateLimitStore`, лимиты по IP и конкретному path+method из `config/auth.php` (до auth и CSRF, чтобы не тратить аутентификацию/CSRF на превышающие лимит запросы);
5. `AuthMiddleware` — создаёт `CookieJar`, определяет `AuthContext` (session → API token → remember-me), применяет cookie;
6. `CsrfMiddleware` — для `POST/PUT/PATCH/DELETE` требует `X-CSRF-Token` или поле `_token` (form-urlencoded); ошибка возвращается JSON `403 {"error":"csrf_failed",...}`.

Все ответы API — `application/json; charset=utf-8`. Ошибки имеют вид `{"error":"...","message":"...","details":{...}}`.

## Эндпоинты

### Публичные / служебные

| Метод и путь | Назначение |
|---|---|
| `GET /health` | Проверка БД + файлового хранилища; `200` при `ok`/`degraded`, `503` при `fail`; добавляет `app`, `environment`, `request_id`, `checks` |
| `GET /health/live` | Liveness (`LivenessHandler`): всегда `200 {"status":"ok"}` |
| `GET /health/ready` | Readiness (`ReadinessHandler`): проверки `database` (`SELECT 1`) и `storage` (каталог сессий); `503` при `fail` |
| `GET /auth/csrf` | Создаёт сессию при необходимости и возвращает `{"csrf_token":"..."}` |

Все небезопасные запросы (`POST`, `DELETE`) требуют CSRF-токен и cookie сессии, полученные через `GET /auth/csrf`. Исключение по смыслу — запросы с API-токеном к `GET`-эндпоинтам (они безопасны и CSRF не требуют).

### Аккаунт и аутентификация

| Метод и путь | Тело / параметры | Успех |
|---|---|---|
| `POST /auth/register` | `{"name?","email","password"}` | `201 {"verification_sent":true}`; письмо со ссылкой `${APP_URL}/verify-email?token=...` отправляется только для нового аккаунта. Повторная регистрация существующего email возвращает тот же `201 {"verification_sent":true}`, не раскрывая существование адреса |
| `POST /auth/login` | `{"email"\|"username","password","remember?":bool}` | `200 {"user":{...}}` или `202 {"status":"2fa_required"}`; неверные данные — `401 {"error":"invalid_credentials"}` |
| `POST /auth/two-factor/verify` | `{"code","remember?":bool}` | `200 {"user":{...}}`; нет challenge — `400`, неверный код — `401`, лимит попыток — `429` |
| `POST /auth/logout` | — | `204` (сессия регенерируется, remember-cookie удаляется) |
| `GET /auth/me` | — | `200 {"user":{...},"auth":{"guard","via_remember","api_token?"}}`; гость — `401` |
| `POST /auth/forgot-password` | `{"email"}` | всегда `202 {"status":"reset_link_sent"}` для валидного email; письмо со ссылкой `${APP_URL}/reset-password?token=...` |
| `POST /auth/reset-password` | `{"token","password","password_confirmation?"}` | `200 {"status":"password_reset"}`; неверный/истёкший токен — `400` |
| `POST /auth/verify-email` | `{"token"}` | `200 {"status":"email_verified","user":{...}}`; повторно/неверно — `400` |

Вход разрешён и до подтверждения email; флаг `user.email_verified` (`email_verified_at`) возвращается в `/auth/me` и ответах. Пароль проверяется `PasswordPolicy` (по умолчанию минимум 8 символов, заглавная, строчная, цифра), хэшируется `PasswordHasher` (Argon2id; параметры через `AUTH_ARGON2_*`). При неверных данных логина существование email не раскрывается.

### Двухфакторная аутентификация (TOTP, требует входа)

| Метод и путь | Тело | Успех |
|---|---|---|
| `POST /auth/2fa/enroll` | — | `200 {"secret":"<base32>","provisioning_uri":"otpauth://...","otpauth_uri":"..."}` (recovery-коды не возвращаются) |
| `POST /auth/2fa/confirm` | `{"code"}` | `200 {"enabled":true,"recovery_codes":[...]}` (коды один раз) |
| `POST /auth/2fa/disable` | `{"code"}` | `200 {"enabled":false}` |

Секреты, pending-состояние, recovery-коды и защита от повторного использования TOTP-шага хранятся в SQL-таблицах `app_two_factor_*`. Активный и pending TOTP-секреты шифруются at rest через `Renesans\Encryption\Encrypter` (XChaCha20-Poly1305) с ключом из `APP_KEY` и AAD, привязанным к `userId` и полю; без `APP_KEY` (минимум 32 символа) операции с 2FA завершаются понятной ошибкой конфигурации, plaintext не записывается. Recovery-коды хешируются быстрым HMAC-SHA256 с солью и `APP_KEY` (legacy Argon2-хеши продолжают проверяться). Plain recovery-коды временно лежат в сессии между `enroll` и `confirm`; если сессия потеряна, `confirm` возвращает `409 pending_enrollment_session_required` и 2FA не включается — начните `enroll` заново.

### Passkeys (WebAuthn)

| Метод и путь | Тело | Успех |
|---|---|---|
| `POST /auth/passkeys/register/options` | — (требует входа) | `200 {"challenge","publicKey"}` |
| `POST /auth/passkeys/register/verify` | `{"clientDataJSON","attestationObject","transports?"}` или `{"response":{...}}` | `201 {"credential_id","user_id","transports","sign_count",...}` |
| `POST /auth/passkeys/login/options` | `{"email"?}` или `{}` | `200 {"challenge","publicKey"}`; без email — discoverable, неизвестный email возвращает те же discoverable-опции с пустым `allowCredentials` (`404` не используется, чтобы не раскрывать существование аккаунта) |
| `POST /auth/passkeys/login/verify` | `{"clientDataJSON","authenticatorData","signature","credentialId"\|"rawId","userHandle"?,"remember?":bool}` или `{"response":{...},"remember?":bool}` | `200 {"user":{...},"remember":bool}`; ошибка — `401` |

RP ID, имя и разрешённые origin задаются `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME`, `WEBAUTHN_ORIGIN` (через запятую можно несколько). По умолчанию `WEBAUTHN_RP_ID=localhost`, а `WEBAUTHN_ORIGIN` берётся из `APP_URL` (`http://localhost:8080`). `WEBAUTHN_USER_VERIFICATION` по умолчанию `required`: passkey-вход без user verification отклоняется; registration привязан к текущему аутентифицированному пользователю (`userId` challenge сверяется, чужая регистрация удаляется), ошибки наружу обобщены (`Passkey registration failed.`). Для реального браузера WebAuthn требует HTTPS или localhost.

### API-токены

| Метод и путь | Аутентификация | Назначение |
|---|---|---|
| `POST /api-tokens` | session + CSRF + ability `api-tokens.manage` | `201 {"token":"rnsp_...","api_token":{"id","name","permissions","expires_at","created_at","last_used_at","revoked_at","fingerprint"}}`; plain-токен возвращается один раз; только интерактивная сессия (не API-токен и не remember-me) |
| `GET /api-tokens` | session + ability `api-tokens.manage` | `200 {"tokens":[...]}` без plain/hash; отозванные содержат `revoked_at`; только интерактивная сессия |
| `DELETE /api-tokens/{id}` | session + CSRF + ability `api-tokens.manage` | `204`; только свой токен, иначе `404`; только интерактивная сессия |
| `GET /api/me` | API-токен (`Authorization: Bearer <token>` или `X-API-Key`) + ability `profile.view` | `200 {"user":{...},"token":{...}}`; гость/невалидный токен — `401`, недостаточно прав токена — `403` |

Тело `POST /api-tokens`: `{"name":"...","permissions?":["profile.view"],"expires_in?":3600}`. Если `expires_in` не передан, действует конечный `AUTH_API_TOKEN_TTL` (по умолчанию `2592000` — 30 дней), бессрочные токены по умолчанию не выдаются. `permissions` должны быть подмножеством permissions пользователя, а при запросе по API-токену — ещё и подмножеством permissions текущего токена. Пустой список `permissions` или отсутствие поля создают токен **без каких-либо прав** (это не wildcard); чтобы выдать токену все права пользователя, перечислите их явно или укажите `["*"]` для пользователя с wildcard-правами. Управление API-токенами (`GET/POST/DELETE /api-tokens`) по API-токену или remember-me запрещено (`403 session_required`) — требуется интерактивная сессия (повторная аутентификация). Права токена учитываются в `Gate`/`AuthContext` (`profile.view`, `api-tokens.manage`, `admin.access` по роли `admin`); для пользователя без API-токена (`apiTokenPermissions === null`) действует обычная семантика permissions пользователя. `GET /api/me` через обычную сессию возвращает `401 api_token_required`, для сессии используйте `/auth/me`.

### Rate limit

Лимиты по IP (`REMOTE_ADDR`, доверенные прокси можно перечислить в `config/auth.php`) и path+method, 429 возвращает JSON `{"error":"rate_limited"}` и заголовки `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset`, `Retry-After`:

- `POST /auth/login`, `/auth/register`, `/auth/forgot-password`, `/auth/reset-password`, `/auth/verify-email` — 5 запросов / 60 сек;
- `POST /auth/two-factor/verify`, `/auth/2fa/*`, `/auth/passkeys/*` — 10 запросов / 60 сек.

## Примеры curl

```bash
BASE=http://127.0.0.1:8080
JAR=/tmp/renesans-cookies.txt

# 1. CSRF-токен и cookie сессии
CSRF=$(curl -s -c "$JAR" "$BASE/auth/csrf" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["csrf_token"];')

# 2. Регистрация
curl -s -b "$JAR" -c "$JAR" -X POST "$BASE/auth/register" \
  -H 'Content-Type: application/json' \
  -H "X-CSRF-Token: $CSRF" \
  -d '{"name":"Alice","email":"alice@example.com","password":"Secret123"}'

# 3. Токен подтверждения email (см. письмо; в тестах — MemoryTransport, локально — временно MAIL_MAILER=log или SMTP)
TOKEN="<token из письма>"
curl -s -b "$JAR" -c "$JAR" -X POST "$BASE/auth/verify-email" \
  -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" \
  -d "{\"token\":\"$TOKEN\"}"

# 4. Вход (сессия обновится)
curl -s -b "$JAR" -c "$JAR" -X POST "$BASE/auth/login" \
  -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" \
  -d '{"email":"alice@example.com","password":"Secret123","remember":true}'

# 5. Текущий пользователь
curl -s -b "$JAR" "$BASE/auth/me"

# 6. API-токен
curl -s -b "$JAR" -X POST "$BASE/api-tokens" \
  -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" \
  -d '{"name":"CLI","permissions":["profile.view"],"expires_in":3600}'

# 7. Запрос с API-токеном
curl -s "$BASE/api/me" -H "Authorization: Bearer rnsp_..."
curl -s "$BASE/api/me" -H "X-API-Key: rnsp_..."
```

Для `POST /auth/forgot-password` вернётся `202` даже для несуществующего валидного email; письмо отправляется только существующему пользователю.

## Почта

`MAIL_MAILER` (безопасный дефолт зависит от `APP_ENV`: `smtp` в production, `memory` в остальных окружениях; в `.env.example` для dev явно указан `memory`):

- `memory` — `MemoryTransport` (удобно для тестов и dev; доступен сервисом `Renesans\Mailer\Transport\MemoryTransport` из контейнера, методы `messages()`, `last()`, `count()`, `clear()`; письма не попадают в логи);
- `smtp` — `SmtpTransport` с `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION` (`none`/`starttls`/`tls`), `MAIL_TIMEOUT`, `MAIL_HELO_DOMAIN`;
- `null` — `NullTransport`, письма отбрасываются без логирования;
- `log` — `LogTransport` пишет письмо через PSR-3 логгер (`LOG_STREAM`/`LOG_LEVEL`), в контексте есть `to`, `subject`, `body` с ссылкой и **токеном**. Используйте только для локальной отладки: в production `log` не является дефолтом и не должен включаться, так как раскрывает токены сброса пароля/подтверждения email.

Отправитель: `MAIL_FROM_ADDRESS`/`MAIL_FROM_NAME` (по умолчанию `no-reply@example.com` и `APP_NAME`). Тема и тексты писем — в `App\Service\AccountMailer`; ссылки строятся от `APP_URL`.

## Конфигурация и `.env`

Полный шаблон — `skeleton/.env.example`. Основные переменные:

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `APP_NAME` | `Renesans Skeleton` | Имя приложения |
| `APP_ENV` | `production` | Окружение (`production` включает `Secure` cookie; `.env.example` явно задаёт `development` для локального запуска) |
| `APP_DEBUG` | `false` | Флаг отладки (`.env.example` явно задаёт `true` для dev) |
| `APP_URL` | `http://localhost:8080` | Базовый URL для ссылок в письмах и origin WebAuthn |
| `APP_KEY` | не задан (fail-closed при использовании 2FA) | Секрет шифрования TOTP-секретов at rest (минимум 32 символа); читается из окружения и не попадает в config-cache. Сгенерировать: `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"` |
| `HTTP_ADDRESS` | `127.0.0.1:8080` | Адрес HTTP-сервера |
| `DB_CONNECTION` | `sqlite` | Соединение из `config/database.php`: `sqlite`, `pgsql`/`postgres`/`postgresql`, `mysql`/`mariadb` |
| `DB_HOST`, `DB_PORT` | `127.0.0.1`, `5432`/`3306` | Хост и порт PostgreSQL/MySQL |
| `DB_DATABASE` | `storage/database.sqlite` (SQLite), `renesans` (PG/MySQL) | Путь к SQLite или имя базы |
| `DB_USERNAME`, `DB_PASSWORD` | `renesans`, пусто | Учётные данные PostgreSQL/MySQL |
| `LOG_CHANNEL`, `LOG_LEVEL`, `LOG_STREAM` | `app`, `info` в production / `debug` в dev, `stderr` | Логгер |
| `MIGRATIONS_TABLE` | `migrations` | Таблица журнала миграций |
| `MAIL_MAILER` | `smtp` в production, `memory` иначе | `memory`, `smtp`, `null` или `log` (только локальная отладка: логирует токены) |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `no-reply@example.com`, `APP_NAME` | Отправитель |
| `MAIL_LOG_LEVEL`, `MAIL_LOG_MAX_BODY_BYTES` | `info`, без ограничения | Настройки log-транспорта |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_TIMEOUT` | `127.0.0.1`, `2525`, пусто, пусто, `none`, `10` | SMTP |
| `SESSION_PATH` | `storage/sessions` | Каталог файловых сессий |
| `SESSION_COOKIE` | `renesans_session` | Имя cookie сессии |
| `SESSION_SECURE` | `false` в dev, `true` в production | Принудительный `Secure` |
| `SESSION_COOKIE_LIFETIME`, `SESSION_IDLE_TIMEOUT`, `SESSION_ABSOLUTE_TIMEOUT` | `0`, `1800`, `86400` | Время жизни cookie/сессии |
| `SESSION_SAME_SITE`, `SESSION_GC_PROBABILITY`, `SESSION_ID_BYTES` | `lax`, `2`, `32` | Атрибуты cookie и GC |
| `AUTH_ARGON2_MEMORY`, `AUTH_ARGON2_TIME`, `AUTH_ARGON2_THREADS` | `65536`, `4`, `2` | Параметры Argon2id (в тестах снижены до `1024/1/1`) |
| `AUTH_PASSWORD_*` | `MIN_LENGTH=8`, `MAX_LENGTH=128`, `REQUIRE_UPPERCASE=true`, `REQUIRE_LOWERCASE=true`, `REQUIRE_DIGIT=true`, `REQUIRE_SYMBOL=false`, `FORBID_WHITESPACE=false` | Политика паролей |
| `AUTH_REMEMBER_COOKIE`, `AUTH_REMEMBER_LIFETIME` | `renesans_remember`, `2592000` | Remember-me |
| `AUTH_API_TOKEN_PREFIX`, `AUTH_API_TOKEN_TTL` | `rnsp_`, `2592000` | Префикс API-токенов и default TTL (30 дней) |
| `AUTH_PASSWORD_RESET_TTL`, `AUTH_EMAIL_VERIFICATION_TTL` | `3600`, `86400` | TTL токенов |
| `AUTH_TWO_FACTOR_ISSUER`, `AUTH_TWO_FACTOR_WINDOW` | `APP_NAME`, `1` | TOTP issuer и окно шагов |
| `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME`, `WEBAUTHN_ORIGIN`, `WEBAUTHN_USER_VERIFICATION` | `localhost`, `APP_NAME`, `APP_URL`, `required` | Параметры WebAuthn (`WEBAUTHN_ORIGIN` — список origin через запятую) |
| `RATE_LIMIT_STORE`, `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DB` | `database` в production / `memory` в dev, `127.0.0.1`, `6379`, пусто, `0` | Хранилище rate limit (`memory`, `database`, `redis`) |

Префикс таблиц auth-storage зафиксирован как `app_` в `config/auth.php` и в миграции.

## Dev/prod заметки

- В dev/тестах `SESSION_SECURE` можно оставить пустым — `Secure` выключается автоматически для `APP_ENV != production`; в production cookie сессии и remember-me получают `Secure`, `HttpOnly`, `SameSite=Lax`.
- Для reverse-proxy rate limit по умолчанию доверяет только `REMOTE_ADDR`; добавьте адреса прокси в `auth.rate_limits.trusted_proxies` в `config/auth.php`.
- Rate limit в production по умолчанию использует `DatabaseRateLimitStore` (`app_rate_limit_buckets`, провайдер `RateLimitServiceProvider` из application-bindings), в dev/тестах — `InMemoryRateLimitStore`; для multi-instance можно задать `RATE_LIMIT_STORE=redis`. Сессии файловые локальные — для нескольких инстансов используйте общее хранилище/Redis.
- `X-Request-Id` принимается только в формате `[A-Za-z0-9._-]{1,128}`; невалидный/слишком длинный ID заменяется новым.
- `SmtpTransport` требует корутинный контекст (HTTP-запросы и тесты работают в корутинах).
- Пароль Argon2id по умолчанию — `65536 KiB / 4 / 2`; не снижайте production-значения, тесты переопределяют их через env.
- `migrate` создаёт `users` и таблицы auth-storage для SQLite, PostgreSQL и MySQL (DDL выбирается по `ConnectionInterface::getDriverName()`); для PG/MySQL задайте `DB_CONNECTION` и параметры подключения.

## Консоль

```bash
docker compose exec -T php php skeleton/bin/console list
docker compose exec -T php php skeleton/bin/console help migrate
docker compose exec -T php php skeleton/bin/console app:hello Renesans
docker compose exec -T php php skeleton/bin/console serve --no-watch --address=127.0.0.1:8090
```

Команды: `app:hello`, `serve` (`--no-watch`, `--prod`, `--watch=DIR`, `--address=HOST:PORT`), `migrate`, `migrate:status`, `migrate:rollback`, `migrate:diff`, `make:migration`, `make:entity`, `orm:schema:create`, `orm:schema:drop`, а также DX-команды:

- `about` — версия PHP/Renesans, окружение, установленные `renesans/*` пакеты, провайдеры, расширения PHP, ключевые настройки без секретов и статус кэша конфигурации;
- `route:list` (`--method=GET`, `--path=/auth`, `--name=...`) — таблица маршрутов из `Router` (для `Closure` выводится файл и строка);
- `config:cache` / `config:clear` (`--path=FILE`) — сборка/удаление `storage/cache/config.json` (путь задаётся `console.config_cache.path` или `ConfigCache::defaultPath()`); кэш хранится как неисполняемый JSON (`format: 2`, права `0600`, проверка владельца/симлинков), `bootstrap.php` подхватывает свежий кэш и игнорирует устаревший, если изменились `config/*.php`/`.env`; старый PHP-кэш `storage/cache/config.php` не читается и удаляется вручную; замыкания и объекты в конфигурации кэшировать нельзя — команда вернёт понятную ошибку;
- `make:controller`, `make:provider`, `make:middleware`, `make:test`, `make:request`, `make:command` — генерация в `src/...` (namespace и пути задаются в `config/console.php` → `console.generators`), с опциями `--path=`, `--namespace=`, `--force`, `--dry-run` и вложенными namespace (`Admin/UserController`).

```bash
docker compose exec -T php php skeleton/bin/console about
docker compose exec -T php php skeleton/bin/console route:list --method=POST --path=/auth
docker compose exec -T php php skeleton/bin/console config:cache
docker compose exec -T php php skeleton/bin/console config:clear
docker compose exec -T php php skeleton/bin/console make:controller Admin/UserController
```

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

`tests/bootstrap.php` регистрирует PSR-4 для `Skeleton\Tests\` и загружает `skeleton/bootstrap.php`. Каждый интеграционный тест создаёт временную SQLite-БД и каталог сессий в `sys_get_temp_dir()`, поднимает приложение через `bootstrap.php`, применяет миграции и собирает реальный middleware pipeline из `config/http.php` и контейнера (`RequestId → SecurityHeaders → Session → RateLimit → Auth → Csrf → Router`), сохраняя cookie между запросами.

Покрыто:

- миграции users + auth-storage таблиц, порядок middleware и резолв из DI, генерация драйвер-специфичного SQL для SQLite/PostgreSQL/MySQL (`MigrationDriversTest`); опциональные интеграционные тесты PG/MySQL пропускаются, если сервер недоступен;
- работу провайдеров сессий, CSRF, security headers, rate limit, почты, health и консольных команд;
- health/readiness (`/health`, `/health/live`, `/health/ready`, 503 при недоступной БД), security-заголовки и HSTS только для HTTPS;
- CSRF (отказ/успех через заголовок и form `_token`), регистрация (без раскрытия существования email), проверка и повторная проверка email, вход/выход, `/auth/me`, `remember-me` ротация и отзыв после logout;
- сброс пароля через токен из письма `MemoryTransport`, повторное использование токена, смена пароля;
- rate limit логина (429 + заголовки, отдельный bucket на IP);
- 2FA: enroll/confirm, вход с TOTP и recovery-кодом, повторное использование recovery-кода, disable;
- passkeys: регистрация, вход по email и discoverable (неизвестный email не раскрывается), remember-cookie, отклонение неверной подписи (синтетический аутентификатор из `Renesans\WebAuthn\Tests\Support`);
- API-токены: выпуск, список, `/api/me` через Bearer и `X-API-Key`, `/auth/me`, ограничения прав (403, пустой список прав — не wildcard), запрет управления токенами по API-токену и попытка расширения scope (`403 session_required`), отзыв, запрет чужого токена (404).

## Ограничения примера

- Вход не требует подтверждённого email — флаг `email_verified` доступен в профиле; при необходимости добавьте проверку в `AuthController::login`.
- Plain recovery-коды 2FA возвращаются в `confirm` только если сессия между `enroll` и `confirm` сохранена; при потере сессии `confirm` отклоняется (`409 pending_enrollment_session_required`), 2FA остаётся выключенной до повторного `enroll`.
- Отозванные API-токены остаются в списке с `revoked_at` (не удаляются физически).
- Для PostgreSQL/MySQL миграции используют драйвер-специфичный DDL (`SERIAL`/`AUTO_INCREMENT`, `JSON`, `TIMESTAMP`/`DATETIME`, inline индексы MySQL); реальные интеграционные тесты с этими серверами автоматически пропускаются при их недоступности.
