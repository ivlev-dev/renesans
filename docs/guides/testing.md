# Тестирование и статический анализ

## PHPUnit

Корневой `phpunit.xml` содержит набор `Root` (корневые `tests/` + проверка версии PHP и расширений)
и по одному набору на пакет; включены `failOnWarning` и `failOnRisky`.

```bash
make composer ARGS="install"
make test                                  # весь набор
make test ARGS="--testsuite=DI"            # один пакет
make test ARGS="--testsuite=OAuth2Server"
make test ARGS="--filter=itAutowiresNestedDependencies"

docker compose exec -T php ./vendor/bin/phpunit packages/http/tests
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

Интеграционные тесты Redis/БД используют сервисы `redis`, `postgres`, `mysql`, `mongo`, `qdrant`,
`manticore` из `docker-compose.yml` (переменные `REDIS_HOST`, `REDIS_PORT`, `REDIS_DB` и т.п.);
при недоступности внешних серверов соответствующие тесты пропускаются.

## PHPStan

```bash
make analyse
make analyse ARGS="packages/orm/src"
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/oauth2-server packages/oidc
```

Уровень 8, baseline отсутствует, код должен соответствовать `strict_types=1`, PSR-12 и строгой
типизации.

## Тестирование HTTP-обработчиков

`renesans/http-message` предоставляет PSR-7 `ServerRequest`/`Response`, поэтому handler, middleware,
router, CSRF, session, auth и WebAuthn можно тестировать без сокета:

```php
<?php

declare(strict_types=1);

use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\MiddlewareDispatcher;

$handler = static fn ($request) => new Response(200, [], 'ok');
$dispatcher = (new MiddlewareDispatcher($handler))->withMiddleware($middleware);

$request = new ServerRequest(
    'POST',
    'https://example.com/login',
    ['Content-Type' => 'application/x-www-form-urlencoded'],
    '_token=abc',
);

$response = $dispatcher->handle($request);
```

Для тестов с корутинами и event loop используйте `new EventLoop()` (или `Loop::set()`/`Loop::reset()`
между сценариями), `CoroutineRunner::run()` для БД, `InMemory*` хранилища
(`InMemoryUserProvider`, `InMemorySessionStore`, `InMemoryRateLimitStore`,
`InMemoryTwoFactorStore`, `InMemoryCredentialStore`, `InMemoryChallengeStore`), `MemoryTransport`
или `FakeMailer` для `renesans/mailer`, инъекцию `clock` (`fn (): int`) для детерминированного
времени.

## Пакет `renesans/testing`

[`renesans/testing`](../../packages/testing/README.md) — dev-пакет с in-process клиентом и фейками
без реальных сокетов, серверов и сети:

- `TestClient`/`HttpTestClient` (`fromHandler`, `fromRouter`, `fromApplication`) и `TestResponse` —
  запросы `get`/`post`/`put`/`patch`/`delete`/`json`/`postJson`, cookie jar, `withServerParam`,
  `withCsrf('/auth/csrf', 'X-CSRF-Token', true)`, `withAuth($kit)`/`loginAs()`, `RequestBuilder`;
- `AuthTestKit`, `SessionTestHelper`, `UserFactory`, `TestUser` — готовый стек `SessionGuard`,
  `PasswordAuthenticator`, `RememberMeManager`, `Gate` и `AuthManager` на in-memory хранилищах;
- `MailerTester`/`FakeMailer` — обёртка `Mailer` + `MemoryTransport` с assertions
  `assertSentTo`/`assertSentCount`, извлечением ссылок `extractLinks()`/`link()` и токенов
  `extractTokens()`/`token()` из писем;
- `FakeHttpClient` — PSR-18 клиент с маршрутами `on()`, очередью `queue()`, журналом
  `requests()`/`assertSent()` для OAuth2/OIDC, S3, webhook и исходящих запросов;
- `TestClock` — управляемое время (`set`/`advance`/`rewind`, `toClosure()`) для сессий, JWT, 2FA,
  rate limit и remember-me;
- `JwtTestHelper` — `JwtManager` с `HmacKey` и `TestClock`: `token()`, `expiredToken()`, `decode()`;
- `ResponseAssertions` — общие PHPUnit-проверки статуса, заголовков и JSON-тела ответа.

```php
<?php

declare(strict_types=1);

use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Testing\TestClient;

$router = new Router();
$router->get('/health', static fn () => new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"status":"ok"}',
));

$response = TestClient::fromRouter($router)->get('/health');

$response->status();        // 200
$response->json('status');  // 'ok'
```

`TestClient` не выполняет редиректы и не парсит multipart автоматически (для upload используйте
`RequestBuilder::withMultipart()`/`withFile()`), а `MailerTester` ищет ссылки/токены в
`Message::$textBody`/`$htmlBody`. Пакет совместим с PHPUnit 12/13 и рассчитан на подключение через
`composer require --dev renesans/testing:^0.1.0`. Для интеграционных тестов `skeleton` использует
настоящий middleware pipeline из конфигурации и тесты `-c skeleton/phpunit.xml`.

## Бенчмарки и пороги

```bash
make bench-packages-quick
make bench-http2-quick
make bench-http-features-quick
make bench-http-client-quick
make bench-servers-quick
php benchmarks/bin/check-thresholds.php --quick
```

Подробнее — в [`benchmarks/THRESHOLDS.md`](../../benchmarks/THRESHOLDS.md) и
[`docs/reference/benchmarks.md`](../reference/benchmarks.md).

## CI

`.github/workflows/ci.yml` выполняет:

- `composer-validate` — `composer validate --strict` и `php -l` всех PHP-файлов;
- `tests` — PHPUnit с сервисами Postgres/MySQL/Mongo/Redis/Qdrant/Manticore;
- `static-analysis` — PHPStan level 8;
- `thresholds-check` — синтаксис `check-thresholds.php` и проверка сохранённых отчётов бенчмарков;
- `benchmarks` — по `workflow_dispatch` или push в `main`: quick-прогоны и проверка свежих порогов.
