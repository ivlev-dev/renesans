# Renesans

**Renesans** — асинхронный backend-фреймворк на PHP 8.6, собранный как монорепозиторий
Composer-пакетов `renesans/*`. В него входят собственный event loop на нативном Polling API,
Fiber-корутины, TCP/TLS-транспорт, HTTP/1.1 и HTTP/2 серверы и клиент, WebSocket, корутиновые
драйверы PostgreSQL/MySQL/SQLite/MongoDB/Redis, ORM с миграциями, полноценный стек
аутентификации (сессии, JWT, API-токены, OAuth2/OIDC, WebAuthn/passkeys, 2FA, rate limiting),
WebDAV, dev-супервизор и production process manager.

## Возможности

- **Event loop и корутины** — `EventLoop` поверх `Io\Poll\*` PHP 8.6, `async`/`await`, `Future`,
  `Channel`, `Mutex`, `Semaphore`, `TaskGroup`, отмена.
- **HTTP/1.1 и HTTP/2** — keep-alive, pipelining, chunked и потоковые тела, PSR-15 middleware,
  роутер, статика с precompressed-сайдкарами, сжатие gzip/deflate/zstd/brotli, in-memory кэш
  ответов, TLS с ALPN `h2`/`http/1.1`, h2c prior knowledge/`Upgrade`, Server Push.
- **HTTP-клиент** — PSR-18, keep-alive пул, h2c, ALPN, редиректы, сжатие, потоковые запросы/ответы,
  server push, синхронный режим вне корутин.
- **WebSocket** — сервер и клиент RFC 6455 поверх HTTP upgrade.
- **Данные** — пул соединений, собственные драйверы PostgreSQL, MySQL, SQLite (без PDO),
  MongoDB/ODM, Redis RESP3, PSR-6/16 кэш, DataMapper ORM, миграции и schema diff, очереди
  `InMemory`/`Redis`/`Database` с воркерами и dead-letter, планировщик cron с Redis-блокировками,
  локальное и S3/MinIO-хранилище с SigV4 и подписанными URL.
- **Auth** — Argon2id-пароли, сессии/cookies/CSRF, session/JWT/API guards, Gate/политики,
  remember-me, password reset/email verification, OAuth2 server/client (device grant, PAR, DPoP,
  JAR/JARM), OIDC RP/Provider, WebAuthn/passkeys, TOTP/HOTP 2FA, rate limiting, Redis/SQL-хранилища
  `renesans/auth-storage`, security-заголовки/CSP/trusted proxies и fuzz/conformance-тесты.
- **Сервисы и инфраструктура** — Application/DI/Config/Console/Logger, события и диспетчер,
  почта (MIME/SMTP/TLS/DKIM), i18n/склонения, feature flags, шифрование XChaCha20-Poly1305 и
  секреты, OpenAPI 3.1, health/readiness/Prometheus/OTel-трейсинг/access log, WebDAV Class 2,
  dev-супервизор с inotify, многопроцессный `Runtime` с graceful reload и TLS reload без рестарта,
  `renesans/testing`, бенчмарки с пороговыми проверками в CI.

## Быстрый старт

```bash
cp .env.example .env
make up
make composer ARGS="install"

docker compose exec -T php php skeleton/bin/console list
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console serve
docker compose exec -T php php skeleton/public/index.php
```

`serve` запускает каркас в dev-режиме с автоперезапуском по inotify (`--no-watch`/`--prod` —
без наблюдателя). В `skeleton` также готов JSON API аутентификации (регистрация, вход с 2FA и
passkeys, сброс пароля, подтверждение email, API-токены, CSRF/rate limit) на SQLite и
`renesans/auth-storage`; см. [`skeleton/README.md`](../skeleton/README.md).

Проверка:

```bash
curl -i -H 'X-Request-Id: demo-1' http://127.0.0.1:8080/health
```

Минимальный HTTP-сервер на `HttpKernel`:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Application\HttpKernel;
use Renesans\Config\Config;
use Renesans\Http\Message\Response;

$app = new Application(__DIR__, new Config([
    'app' => ['env' => 'development'],
    'http' => [
        'address' => '127.0.0.1:8080',
        'handler' => static fn ($request) => new Response(200, ['Content-Type' => 'text/plain'], 'OK'),
        'middleware' => [],
    ],
]));

(new HttpKernel($app))->run();
```

## Документация

### Гайды

- [Установка и запуск окружения](guides/installation.md)
- [Конфигурация, DI, Application и консоль](guides/config-di-console.md)
- [HTTP-сервер, роутер, middleware, статика, сжатие и кэш](guides/http-server.md)
- [WebSocket](guides/websocket.md)
- [База данных, SQLite, миграции и ORM](guides/database.md)
- [Redis и кэш](guides/redis-cache.md)
- [Сессии, cookies и CSRF](guides/sessions-cookies-csrf.md)
- [Аутентификация, авторизация, API-токены и rate limiting](guides/auth.md)
- [Двухфакторная аутентификация и WebAuthn/passkeys](guides/two-factor-webauthn.md)
- [OAuth 2.0 и OpenID Connect](guides/oauth2-oidc.md)
- [WebDAV](guides/webdav.md)
- [Dev-режим: serve и inotify](guides/dev-mode.md)
- [Production deployment, релиз и масштабирование](guides/production.md)
- [Тестирование и статический анализ](guides/testing.md)

### Архитектура

- [Обзор архитектуры монорепозитория](architecture/overview.md)
- [Жизненный цикл HTTP/1.1 и HTTP/2 запроса](architecture/http-lifecycle.md)
- [Event loop и корутины](architecture/event-loop.md)
- [Application, DI и конфигурация](architecture/application-di.md)
- [Архитектура auth-стека](architecture/auth-stack.md)
- [OAuth2 и OpenID Connect](architecture/oauth2-oidc.md)
- [WebAuthn/passkeys и 2FA](architecture/webauthn-2fa.md)
- [Персистентность и auth-хранилища](architecture/persistence.md)
- [Dev- и production-рантайм](architecture/runtime-dev.md)

### Справочники

- [Пакеты: namespace и назначение](reference/packages.md)
- [Команды Makefile и консоли](reference/commands.md)
- [Бенчмарки и пороги](reference/benchmarks.md)
- [Окружение, Docker-сервисы и переменные](reference/environment.md)

Дополнительно: [`benchmarks/THRESHOLDS.md`](../benchmarks/THRESHOLDS.md),
[`skeleton/README.md`](../skeleton/README.md), [`benchmarks/README.md`](../benchmarks/README.md) и
README каждого пакета в `packages/<name>/README.md`.
