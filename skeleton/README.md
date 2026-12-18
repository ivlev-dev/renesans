# Renesans Skeleton

Рабочий пример приложения на фреймворке Renesans (PHP 8.6, `strict_types=1`): ORM и миграции на SQLite, PSR-3 логгер, HTTP/1.1-сервер, а также полноценный JSON API для аутентификации и управления доступом на пакетах `renesans/auth`, `renesans/auth-storage`, `renesans/session`, `renesans/cookie`, `renesans/csrf`, `renesans/rate-limit`, `renesans/two-factor`, `renesans/webauthn`, `renesans/password`, `renesans/mailer`.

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
├── bootstrap.php                       # Application + регистрация провайдеров
├── config/
│   ├── app.php                         # имя, URL, окружение, debug
│   ├── auth.php                        # пароли, 2FA, WebAuthn, API-токены, rate limits
│   ├── console.php                     # консольные команды
│   ├── database.php                    # SQLite по умолчанию
│   ├── http.php                        # адрес, Router, порядок middleware
│   ├── logging.php                     # PSR-3 логгер
│   ├── mail.php                        # log/memory/smtp транспорт
│   ├── migrations.php                  # пути миграций
│   ├── orm.php                         # классы сущностей
│   └── session.php                     # файловые сессии, cookie
├── migrations/
│   ├── 20261216000000_create_users_table.php
│   └── 20261216000100_create_auth_tables.php
├── public/index.php                    # HTTP-точка входа (HttpKernel)
├── src/
│   ├── Controller/ApiController.php    # JSON-ответы, разбор JSON/form тела
│   ├── Controller/Auth/*Controller.php # контроллеры auth/API
│   ├── Entity/User.php                 # сущность users + UserInterface
│   ├── Http/Middleware/RequestIdMiddleware.php
│   ├── Provider/AppServiceProvider.php # DI-wiring всех сервисов и маршрутов
│   ├── Provider/OrmUserProvider.php    # UserProviderInterface поверх ORM
│   └── Service/AccountMailer.php       # письма подтверждения и сброса пароля
├── storage/                            # SQLite, сессии, логи (игнорируется git)
└── tests/                              # PHPUnit-тесты каркаса и auth/API
```

## База данных и миграции

По умолчанию SQLite-файл `skeleton/storage/database.sqlite` (`DB_DATABASE`). Первая миграция создаёт `users` (включая `password_hash`, `roles`, `permissions`, `email_verified_at`), вторая — все таблицы `renesans/auth-storage` через `AuthSchema` с префиксом `app_` (`app_auth_remember_tokens`, `app_auth_api_tokens`, `app_auth_password_reset_tokens`, `app_auth_email_verification_tokens`, `app_two_factor_*`, `app_webauthn_*` и др.).

```bash
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console migrate:status
docker compose exec -T php php skeleton/bin/console migrate:rollback
```

Пользователь `App\Entity\User` реализует `Renesans\Auth\UserInterface`: роли по умолчанию `["user"]`, базовые permissions `["profile.view", "api-tokens.manage"]`. `App\Provider\OrmUserProvider` реализует `UserProviderInterface` (`retrieveById`, `retrieveByCredentials` по нормализованному email, `updatePassword`) и дополнительно `findByEmail`.

## HTTP и middleware

Порядок middleware задан в `config/http.php` и резолвится `HttpKernel` из DI-контейнера:

1. `RequestIdMiddleware` — `X-Request-Id` и атрибут `request_id`;
2. `SessionMiddleware` — `FileSessionStore` в `SESSION_PATH` (по умолчанию `storage/sessions`), cookie `HttpOnly`, `SameSite=Lax`, `Secure` в production;
3. `AuthMiddleware` — создаёт `CookieJar`, определяет `AuthContext` (session → API token → remember-me), применяет cookie;
4. `CsrfMiddleware` — для `POST/PUT/PATCH/DELETE` требует `X-CSRF-Token` или поле `_token` (form-urlencoded); ошибка возвращается JSON `403 {"error":"csrf_failed",...}`;
5. `RateLimitMiddleware` — `InMemoryRateLimitStore`, лимиты по IP и конкретному path+method из `config/auth.php`.

Все ответы API — `application/json; charset=utf-8`. Ошибки имеют вид `{"error":"...","message":"...","details":{...}}`.

## Эндпоинты

### Публичные / служебные

| Метод и путь | Назначение |
|---|---|
| `GET /health` | Проверка работоспособности |
| `GET /auth/csrf` | Создаёт сессию при необходимости и возвращает `{"csrf_token":"..."}` |

Все небезопасные запросы (`POST`, `DELETE`) требуют CSRF-токен и cookie сессии, полученные через `GET /auth/csrf`. Исключение по смыслу — запросы с API-токеном к `GET`-эндпоинтам (они безопасны и CSRF не требуют).

### Аккаунт и аутентификация

| Метод и путь | Тело / параметры | Успех |
|---|---|---|
| `POST /auth/register` | `{"name?","email","password"}` | `201 {"user":{...},"verification_sent":true}`; письмо со ссылкой `${APP_URL}/verify-email?token=...` |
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

Секреты, pending-состояние, recovery-коды и защита от повторного использования TOTP-шага хранятся в SQL-таблицах `app_two_factor_*`. Секреты и recovery-коды в ответе `enroll`/`confirm` используют сессию: plain recovery-коды временно лежат в сессии между `enroll` и `confirm`, поэтому подтверждать нужно в той же сессии.

### Passkeys (WebAuthn)

| Метод и путь | Тело | Успех |
|---|---|---|
| `POST /auth/passkeys/register/options` | — (требует входа) | `200 {"challenge","publicKey"}` |
| `POST /auth/passkeys/register/verify` | `{"clientDataJSON","attestationObject","transports?"}` или `{"response":{...}}` | `201 {"credential_id","user_id","transports","sign_count",...}` |
| `POST /auth/passkeys/login/options` | `{"email"?}` или `{}` | `200 {"challenge","publicKey"}`; без email — discoverable, неизвестный email — `404` |
| `POST /auth/passkeys/login/verify` | `{"clientDataJSON","authenticatorData","signature","credentialId"\|"rawId","userHandle"?,"remember?":bool}` или `{"response":{...},"remember?":bool}` | `200 {"user":{...},"remember":bool}`; ошибка — `401` |

RP ID, имя и разрешённые origin задаются `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME`, `WEBAUTHN_ORIGIN` (через запятую можно несколько). По умолчанию `WEBAUTHN_RP_ID=localhost`, а `WEBAUTHN_ORIGIN` берётся из `APP_URL` (`http://localhost:8080`). Для реального браузера WebAuthn требует HTTPS или localhost.

### API-токены

| Метод и путь | Аутентификация | Назначение |
|---|---|---|
| `POST /api-tokens` | session + CSRF + ability `api-tokens.manage` | `201 {"token":"rnsp_...","api_token":{"id","name","permissions","expires_at","created_at","last_used_at","revoked_at","fingerprint"}}`; plain-токен возвращается один раз |
| `GET /api-tokens` | auth + ability `api-tokens.manage` | `200 {"tokens":[...]}` без plain/hash; отозванные содержат `revoked_at` |
| `DELETE /api-tokens/{id}` | auth + CSRF + ability `api-tokens.manage` | `204`; только свой токен, иначе `404` |
| `GET /api/me` | API-токен (`Authorization: Bearer <token>` или `X-API-Key`) + ability `profile.view` | `200 {"user":{...},"token":{...}}`; гость/невалидный токен — `401`, недостаточно прав токена — `403` |

Тело `POST /api-tokens`: `{"name":"...","permissions?":["profile.view"],"expires_in?":3600}`. `permissions` должны быть подмножеством permissions пользователя; пустой список означает неограниченный токен (действуют permissions пользователя). Права токена учитываются в `Gate`/`AuthContext` (`profile.view`, `api-tokens.manage`, `admin.access` по роли `admin`). `GET /api/me` через обычную сессию возвращает `401 api_token_required`, для сессии используйте `/auth/me`.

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

# 3. Токен подтверждения email (см. письмо в логе или MemoryTransport в тестах)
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

`MAIL_MAILER`:

- `log` (по умолчанию) — `LogTransport` пишет письмо через PSR-3 логгер (`LOG_STREAM`/`LOG_LEVEL`), в контексте есть `to`, `subject`, `body` с ссылкой и токеном;
- `memory` — `MemoryTransport` (удобно для тестов; доступен сервисом `Renesans\Mailer\Transport\MemoryTransport` из контейнера, методы `messages()`, `last()`, `count()`, `clear()`);
- `smtp` — `SmtpTransport` с `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION` (`none`/`starttls`/`tls`), `MAIL_TIMEOUT`, `MAIL_HELO_DOMAIN`.

Отправитель: `MAIL_FROM_ADDRESS`/`MAIL_FROM_NAME` (по умолчанию `no-reply@example.com` и `APP_NAME`). Тема и тексты писем — в `App\Service\AccountMailer`; ссылки строятся от `APP_URL`.

## Конфигурация и `.env`

Полный шаблон — `skeleton/.env.example`. Основные переменные:

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `APP_NAME` | `Renesans Skeleton` | Имя приложения |
| `APP_ENV` | `development` | Окружение (`production` включает `Secure` cookie) |
| `APP_DEBUG` | `true` | Флаг отладки |
| `APP_URL` | `http://localhost:8080` | Базовый URL для ссылок в письмах и origin WebAuthn |
| `HTTP_ADDRESS` | `127.0.0.1:8080` | Адрес HTTP-сервера |
| `DB_CONNECTION` | `sqlite` | Соединение из `config/database.php` |
| `DB_DATABASE` | `storage/database.sqlite` | Путь к SQLite |
| `LOG_CHANNEL`, `LOG_LEVEL`, `LOG_STREAM` | `app`, `debug`, `stderr` | Логгер |
| `MIGRATIONS_TABLE` | `migrations` | Таблица журнала миграций |
| `MAIL_MAILER` | `log` | `log`, `memory` или `smtp` |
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
| `AUTH_API_TOKEN_PREFIX` | `rnsp_` | Префикс API-токенов |
| `AUTH_PASSWORD_RESET_TTL`, `AUTH_EMAIL_VERIFICATION_TTL` | `3600`, `86400` | TTL токенов |
| `AUTH_TWO_FACTOR_ISSUER`, `AUTH_TWO_FACTOR_WINDOW` | `APP_NAME`, `1` | TOTP issuer и окно шагов |
| `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME`, `WEBAUTHN_ORIGIN` | `localhost`, `APP_NAME`, `APP_URL` | Параметры WebAuthn (`WEBAUTHN_ORIGIN` — список origin через запятую) |

Префикс таблиц auth-storage зафиксирован как `app_` в `config/auth.php` и в миграции.

## Dev/prod заметки

- В dev/тестах `SESSION_SECURE` можно оставить пустым — `Secure` выключается автоматически для `APP_ENV != production`; в production cookie сессии и remember-me получают `Secure`, `HttpOnly`, `SameSite=Lax`.
- Для reverse-proxy rate limit по умолчанию доверяет только `REMOTE_ADDR`; добавьте адреса прокси в `auth.rate_limits.trusted_proxies` в `config/auth.php`.
- Rate limit использует `InMemoryRateLimitStore` (состояние живёт в процессе; для multi-worker production замените на Redis-хранилище). Сессии файловые локальные — для нескольких инстансов используйте общее хранилище/Redis.
- `SmtpTransport` требует корутинный контекст (HTTP-запросы и тесты работают в корутинах).
- Пароль Argon2id по умолчанию — `65536 KiB / 4 / 2`; не снижайте production-значения, тесты переопределяют их через env.
- `migrate` создаёт таблицы auth-storage для SQLite (`AuthSchema` с драйвером `sqlite`); для PostgreSQL/MySQL замените DDL-часть миграции на `AuthSchema::statements('pgsql'|'mysql')` и настройте подключение.

## Консоль

```bash
docker compose exec -T php php skeleton/bin/console list
docker compose exec -T php php skeleton/bin/console help migrate
docker compose exec -T php php skeleton/bin/console app:hello Renesans
docker compose exec -T php php skeleton/bin/console serve --no-watch --address=127.0.0.1:8090
```

Команды: `app:hello`, `serve` (`--no-watch`, `--prod`, `--watch=DIR`, `--address=HOST:PORT`), `migrate`, `migrate:status`, `migrate:rollback`, `migrate:diff`, `make:migration`, `make:entity`, `orm:schema:create`, `orm:schema:drop`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

`tests/bootstrap.php` регистрирует PSR-4 для `Skeleton\Tests\` и загружает `skeleton/bootstrap.php`. Каждый интеграционный тест создаёт временную SQLite-БД и каталог сессий в `sys_get_temp_dir()`, поднимает приложение через `bootstrap.php`, применяет миграции и собирает реальный middleware pipeline из `config/http.php` и контейнера (`RequestId → Session → Auth → Csrf → RateLimit → Router`), сохраняя cookie между запросами.

Покрыто:

- миграции users + auth-storage таблиц, порядок middleware и резолв из DI;
- CSRF (отказ/успех через заголовок и form `_token`), регистрация, проверка и повторная проверка email, вход/выход, `/auth/me`, `remember-me` ротация и отзыв после logout;
- сброс пароля через токен из письма `MemoryTransport`, повторное использование токена, смена пароля;
- rate limit логина (429 + заголовки, отдельный bucket на IP);
- 2FA: enroll/confirm, вход с TOTP и recovery-кодом, повторное использование recovery-кода, disable;
- passkeys: регистрация, вход по email и discoverable, remember-cookie, отклонение неверной подписи (синтетический аутентификатор из `Renesans\WebAuthn\Tests\Support`);
- API-токены: выпуск, список, `/api/me` через Bearer и `X-API-Key`, `/auth/me`, ограничения прав (403), отзыв, запрет чужого токена (404).

## Ограничения примера

- Вход не требует подтверждённого email — флаг `email_verified` доступен в профиле; при необходимости добавьте проверку в `AuthController::login`.
- Plain recovery-коды 2FA возвращаются в `confirm` только если сессия между `enroll` и `confirm` сохранена; при потере сессии коды сгенерируются заново только при повторном enrollment.
- Отозванные API-токены остаются в списке с `revoked_at` (не удаляются физически).
- Таблица `users` и auth-storage SQLite-DDL рассчитаны на SQLite из коробки; для других СУБД адаптируйте миграции.
