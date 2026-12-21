# Testing and static analysis

## PHPUnit

Root `phpunit.xml` has suite `Root` (root `tests/` plus PHP version/extension check) and one suite
per package; `failOnWarning` and `failOnRisky` are enabled.

```bash
make composer ARGS="install"
make test                                  # all root suites
make test ARGS="--testsuite=DI"            # one package
make test ARGS="--filter=itAutowiresNestedDependencies"
make test-skeleton                         # PHPUnit -c skeleton/phpunit.xml

docker compose exec -T php ./vendor/bin/phpunit packages/http/tests
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

Redis/Postgres/MySQL/Mongo/Qdrant/Manticore integration tests use services from
`docker-compose.yml` (variables `REDIS_HOST`, `REDIS_PORT`, `REDIS_DB`, etc.) and are skipped when
the corresponding service is unreachable. Protocol/TLS tests often use local fake sockets/pairs and
run without services. Every test boots a fresh `EventLoop`/container state; call `Loop::reset()`
between coroutine scenarios.

## Static analysis and style

```bash
make analyse
make analyse ARGS="packages/orm/src"
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/oauth2-server packages/oidc
make cs
make cs-fix
```

PHPStan level 8, strict types, no baseline; analyzed paths: `src`, `packages` (package tests
excluded), `skeleton/src`, root `tests`, `benchmarks/src`. Style is checked with PHP-CS-Fixer
(`@PSR12` config `.php-cs-fixer.dist.php`); CI runs dry-run on clean directories (`skeleton/src`,
`benchmarks/src`) and new code should follow PSR-12. All code must use `declare(strict_types=1)`.

CI (`.github/workflows/ci.yml`) additionally runs `composer validate --strict` for root, skeleton,
all packages and benchmarks, `composer audit --locked`, `php -l`, PHPUnit with PCOV coverage, PHPStan
and CS checks, plus quick benchmark threshold checks (`check-thresholds.php --quick`).

## Testing HTTP handlers without sockets

PSR-7 `ServerRequest`/`Response` from `renesans/http-message` allow in-process handler/middleware
tests:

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

For coroutine/event loop tests use `new EventLoop()` (or `Loop::set()`/`Loop::reset()` between
scenarios), `CoroutineRunner::run()` for DB, `InMemory*` stores (`InMemoryUserProvider`,
`InMemorySessionStore`, `InMemoryRateLimitStore`, `InMemoryTwoFactorStore`, `InMemoryCredentialStore`,
`InMemoryChallengeStore`), `MemoryTransport`/`FakeMailer` for `renesans/mailer`, and injectable
`clock` (`fn (): int`) for deterministic time.

## Package `renesans/testing`

Dev package ([README](../../packages/testing/README.md)) with in-process client and fakes — no real
sockets/servers/network:

- `TestClient`/`HttpTestClient` (`fromHandler`, `fromRouter`, `fromApplication`) and `TestResponse`
  — `get/post/put/patch/delete/json/postJson`, cookie jar, `withServerParam`,
  `withCsrf('/auth/csrf', 'X-CSRF-Token', true)`, `withAuth($kit)`/`loginAs()`, `RequestBuilder`;
- `AuthTestKit`, `SessionTestHelper`, `UserFactory`, `TestUser` — ready auth stack
  (`SessionGuard`, `PasswordAuthenticator`, `RememberMeManager`, `Gate`, `AuthManager`) on in-memory
  stores;
- `MailerTester`/`FakeMailer` — wrapper around `Mailer` + `MemoryTransport` with assertions
  `assertSentTo`/`assertSentCount`, link extraction `extractLinks()`/`link()`, token extraction
  `extractTokens()`/`token()`;
- `FakeHttpClient` — PSR-18 client with routes `on()`, queue `queue()`, request log
  `requests()`/`assertSent()` for OAuth2/OIDC, S3, webhooks, outbound requests;
- `TestClock` — controllable time (`set`/`advance`/`rewind`, `toClosure()`) for sessions, JWT, 2FA,
  rate limit, remember-me;
- `JwtTestHelper` — `JwtManager` with `HmacKey` and `TestClock`: `token()`, `expiredToken()`,
  `decode()`;
- `ResponseAssertions` — PHPUnit assertions for status, headers and JSON body.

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

`TestClient` does not follow redirects and does not parse multipart automatically (use
`RequestBuilder::withMultipart()`/`withFile()`); `MailerTester` searches `Message::$textBody`/
`$htmlBody`. `skeleton` tests use the real middleware pipeline from `config/http.php` and container
(`RequestId → SecurityHeaders → Session → RateLimit → Auth → Csrf → Router`) and temporary SQLite
DB/session dirs.

## End-to-end flow (HTTP → auth → email → assertion)

1. Application/router: `TestClient::fromRouter($router)` for handlers or
   `TestClient::fromApplication($app)`/real skeleton pipeline for full flows.
2. Isolated stores/time: `AuthTestKit`/`SessionTestHelper`, `InMemory*` stores and `TestClock`.
3. Mail/external calls: `MailerTester`/`FakeMailer` around `MemoryTransport`; `FakeHttpClient` for
   OAuth2/OIDC/S3/webhooks.

```php
// Sketch: register → read token from MemoryTransport → verify email
$client = TestClient::fromApplication($app);
$client->withCsrf('/auth/csrf', 'X-CSRF-Token', true);
$response = $client->postJson('/auth/register', [
    'name' => 'Alice',
    'email' => 'alice@example.com',
    'password' => 'Secret123',
]);
$response->status(); // 201
$text = $transport->last()?->textBody ?? '';
```

For real `HttpServer` integration tests run inside coroutines/EventLoop and always call
`$server->stop()` in `finally` to release sockets.

## Documentation/API checks

```bash
php scripts/generate-api-reference.php   # local PHP 8.6
make docs-api                            # inside Docker container
```

The generator scans `packages/*/src`, uses Composer autoload + Reflection, skips `...\Internal`
namespaces and `@internal` members, and writes `docs/reference/api/index.md` plus per-package pages.
Validate `docs/mkdocs.yml` YAML and relative links separately before committing docs changes.

## Limitations

- No browser/E2E tests in this repo; visual/UI testing is not applicable (API-only).
- External service integration tests are skipped when services are down; CI runs them with Docker
  services. Run `make test` locally with `make up` to cover drivers/stores.
- Benchmark thresholds depend on machine/environment; local runs are informational, CI compares
  quick reports against `benchmarks/thresholds.json`.

See also: [Russian testing guide](../guides/testing.md), [Skeleton](../../skeleton/README.md).
