# Quickstart

This page shows the shortest path to a running Renesans application. All commands run inside the
`php` container (`renesans/php:8.6`, PHP 8.6 CLI NTS) or with a local PHP 8.6.

## 1. Prepare the environment

```bash
cp .env.example .env
make up                     # build the PHP image and start services
make ps                     # postgres, mysql, mongo, redis, qdrant, manticore, php
make composer ARGS="install"
```

Service ports are not published to the host; containers communicate inside the `renesans` network
(`postgres`, `mysql`, `mongo`, `redis`, `qdrant`, `manticore`).

## 2. Run the skeleton API

[`skeleton/`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md) is a complete API-only example: SQLite + ORM + migrations,
PSR-3 logging, JSON auth API (sessions, CSRF, 2FA, passkeys, API tokens), security headers and
health endpoints.

```bash
cp skeleton/.env.example skeleton/.env
# set APP_KEY (>=32 chars) for 2FA secret encryption (fail-closed without it)
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console serve
```

In another terminal:

```bash
curl -i http://127.0.0.1:8080/health
curl -i http://127.0.0.1:8080/health/live
curl -i http://127.0.0.1:8080/health/ready
curl -s -c /tmp/jar http://127.0.0.1:8080/auth/csrf
```

`GET /health` reports database and storage checks (`200` for `ok`/`degraded`, `503` for `fail`),
`/health/live` is liveness, `/health/ready` is readiness. Skeleton responses include security
headers from `SecurityHeadersMiddleware` (strict CSP, `X-Frame-Options`, `nosniff`, HSTS for HTTPS
only, removal of `Server`/`X-Powered-By`).

Run the skeleton test suite:

```bash
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

## 3. Minimal HTTP server

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer; // renesans/http-server (or metapackage renesans/http)
use Renesans\Http\Message\Response;
use Renesans\Http\Router; // renesans/http-core
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

$server = new HttpServer('127.0.0.1:8080');

$router = new Router();
$router->get('/health', static fn (): ResponseInterface => new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"status":"ok"}',
));
$router->get('/users/{id:\d+}', static function (ServerRequestInterface $request): ResponseInterface {
    return new Response(
        200,
        ['Content-Type' => 'application/json'],
        json_encode(['id' => $request->getAttribute('id')], JSON_THROW_ON_ERROR),
    );
});

$server->setHandler($router);
$server->start();

async(static function () use ($server): void {
    delay(30.0);
    $server->stop(1.0);
});

Loop::run();
Loop::reset();
```

`HttpServer` comes from `renesans/http-server`; the `renesans/http` compatibility metapackage
installs both `http-server` and `http-core` (router/middleware without transport). Inside handlers
and coroutines `Loop::get()` returns the server's loop; for isolated scenarios use
`Loop::scoped($loop, fn () => ...)` with an explicit `EventLoop` (`Loop::set()`/`reset()` only
manage the process-wide fallback loop).

## 4. Minimal Application + HttpKernel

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
        'options' => ['keep_alive_timeout' => 10.0],
    ],
]));

(new HttpKernel($app))->run();
```

## Next steps

- [Installation](installation.md)
- [Configuration and environment](configuration.md)
- [HTTP server, routing and middleware](http-server.md)
- [Dependency injection](di.md)
- [Authentication and security](auth-security.md)
- [Full Russian guides](../index.md) and [packages reference](../reference/packages.md)
