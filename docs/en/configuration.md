# Configuration and environment

Renesans configuration is plain PHP files returning arrays, loaded with typed environment access.
The application base path is passed to `Application`; `config/<name>.php` files are loaded with a
local `$env` variable.

## Config, Env and Dotenv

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

$values = Dotenv::parse("HOST=localhost\nPORT=5432\nDSN=\"postgres://\${HOST}:\$PORT/db\"\n");
```

- `Config` stores nested arrays with dot-notation (`get()`, `fromDirectory()`).
- `Env` is a typed wrapper around environment values (`string`, `int`, `float`, `bool`, etc.) with
  optional `.env` file loading; variables already present in the process environment are not
  overwritten.
- `Dotenv` is a dependency-free `.env` parser (quotes, `${VAR}` interpolation).

Config file example (`config/database.php`):

```php
<?php

declare(strict_types=1);

return [
    'default' => 'sqlite',
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => __DIR__ . '/../storage/database.sqlite',
        ],
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => (string) $env->get('DB_HOST', 'postgres'),
            'port' => $env->int('DB_PORT', 5432),
            'database' => (string) $env->get('DB_DATABASE', 'renesans'),
            'username' => (string) $env->get('DB_USERNAME', 'renesans'),
            'password' => (string) $env->get('DB_PASSWORD', ''),
        ],
    ],
];
```

## Application configuration

`Application` receives the base path and optional `Config`/`Env`/container/loop. Typical sections
read by bundled providers and `HttpKernel`:

| Section | Purpose |
|---|---|
| `app` | `env` (`production`/`development`/`testing`), `debug`, `name`, `url`, `providers` (service provider classes) |
| `http` | `address`, `handler`, `middleware`, `options` (`HttpServerOptions` fields), `server_options` (`ServerOptions`/TLS), `shutdown_timeout` |
| `logging` | `channel`, `level`, `format`, `handlers` (see [Logger](../../packages/logger/README.md)) |
| `database` / `orm` | connections and entity classes for `OrmServiceProvider`/`MigrationServiceProvider` |
| `cache` | default store and `stores` (`memory`, `file`, `redis`) for `CacheServiceProvider` |
| `session`, `auth`, `mail`, `queue`, `scheduler` | package-specific configuration consumed by their providers and `skeleton` |

```php
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;

$app = new Application(__DIR__, new Config([
    'app' => ['env' => 'development', 'debug' => true],
]), new Env());

$app->boot();
$config = $app->getConfig();
$app->shutdown();
```

`Application::boot()` is idempotent: it calls `register()` then `boot()` for every provider.
`shutdown()` runs shutdown callbacks in reverse order and disposes container services (connection
pools, Redis clients, log handlers, etc.). Providers are added via `app.providers` or
`$app->register(new MyServiceProvider())`.

## Environment variables in skeleton

Full template: [`skeleton/.env.example`](../../skeleton/.env.example).

| Variable | Default | Purpose |
|---|---|---|
| `APP_NAME` | `Renesans Skeleton` | Application name |
| `APP_ENV` | `production` | Environment (`production` enables `Secure` cookies) |
| `APP_DEBUG` | `false` | Debug flag |
| `APP_URL` | `http://localhost:8080` | Base URL for emails/WebAuthn origin |
| `HTTP_ADDRESS` | `127.0.0.1:8080` | HTTP listen address |
| `DB_CONNECTION` | `sqlite` | Connection name from `config/database.php` |
| `DB_DATABASE` | `storage/database.sqlite` | SQLite file path |
| `LOG_CHANNEL`, `LOG_LEVEL`, `LOG_STREAM` | `app`, `debug`, `stderr` | PSR-3 logger |
| `MIGRATIONS_TABLE` | `migrations` | Migrations journal table |
| `MAIL_MAILER` | `smtp` in production, `memory` otherwise | `memory`, `smtp`, `null`, or `log` (local debugging only; logs tokens) |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_TIMEOUT` | `127.0.0.1`, `2525`, empty, empty, `none`, `10` | SMTP transport |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `no-reply@example.com`, `APP_NAME` | Sender |
| `SESSION_PATH`, `SESSION_COOKIE` | `storage/sessions`, `renesans_session` | File session store |
| `SESSION_SECURE` | `false` in dev, `true` in production | Force `Secure` cookie attribute |
| `SESSION_COOKIE_LIFETIME`, `SESSION_IDLE_TIMEOUT`, `SESSION_ABSOLUTE_TIMEOUT` | `0`, `1800`, `86400` | Session/cookie timeouts |
| `AUTH_ARGON2_MEMORY`, `AUTH_ARGON2_TIME`, `AUTH_ARGON2_THREADS` | `65536`, `4`, `2` | Argon2id cost |
| `AUTH_PASSWORD_*` | min 8, upper/lower/digit required | Password policy |
| `AUTH_API_TOKEN_PREFIX` | `rnsp_` | API token prefix |
| `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME`, `WEBAUTHN_ORIGIN` | `localhost`, `APP_NAME`, `APP_URL` | WebAuthn parameters |

## Secrets and limitations

- Never commit `.env` or secret files; keep secrets in environment variables or encrypted secret
  stores (`Renesans\Encryption\EnvSecrets`/`JsonFileSecrets`).
- `Config`/`Env` are loaded once at boot; changing env variables at runtime does not reload them.
- There is no config caching layer; config files are plain PHP and are executed on boot.
- `.env` loading does not override already-defined process environment variables.
- For multi-worker deployments, session/auth/rate-limit/cache state must live in shared Redis/SQL
  stores rather than local files or memory (see [Production](production.md)).

Next: [Dependency injection](di.md), [HTTP server](http-server.md).
