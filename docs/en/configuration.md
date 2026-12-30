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
| `logging` | `channel`, `level`, `format`, `handlers` (see [Logger](https://github.com/ivlev-dev/renesans/blob/main/packages/logger/README.md)) |
| `database` / `orm` | connections and entity classes for `Bindings\Orm\OrmServiceProvider` / `Bindings\Migrations\MigrationServiceProvider` (`renesans/application-bindings`) |
| `cache` | default store and `stores` (`memory`, `file`, `redis`) for `Bindings\Cache\CacheServiceProvider` |
| `session`, `auth`, `mail`, `queue`, `scheduler`, `rate_limit`, `webhooks` | package-specific configuration consumed by their providers and `skeleton`; `rate_limit` forbids an implicit `memory` store in production (set a shared store or `allow_implicit_memory: true`), `scheduler`/`runDue` defaults to `taskTimeoutSeconds=300`, SMTP `AUTH` without TLS is rejected unless `allowInsecureAuth` is explicitly enabled |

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
`$app->register(new MyServiceProvider())`. Bundled providers live in `renesans/application-bindings`
(namespace `Renesans\Bindings\<Domain>`); domain packages do not depend on `application`/`console`.

## Config caching

`ConfigCache` (`renesans/config`) compiles `config/*.php` into a non-executable JSON data envelope
(`format: 2`; the file name `storage/cache/config.php` is kept for backward compatibility, but the
contents are JSON and the file is **never** included/required as PHP). It is written atomically
with directory permissions `0700` and file permissions `0600`; on read the cache rejects symlinks,
files not owned by the current user, and group/other-accessible permissions. The payload is
decoded with `unserialize(..., ['allowed_classes' => false])` plus an object-free check, and
closures/resources/objects are rejected at compile time with the offending config key. The cache
is invalidated when any `config/*.php` **or `.env`/`.env.local`** changes (SHA-256 hashes are
stored in the envelope). Legacy PHP caches (format 1) are never executed and are ignored
(`load()` throws `ConfigException`, `isFresh()` returns `false`, `loadIfFresh()` returns `null`) —
rebuild them with `config:cache`. Owner verification requires `ext-posix`
(`posix_geteuid()`): without it the cache fails closed (`store()`/`compile()`/`load()` throw
`ConfigException`, `isFresh()` returns `false`, `loadIfFresh()` returns `null`) unless the
explicit unsafe opt-in `ConfigCache::allowInsecureMissingPosixFallback(true)` is enabled, which
falls back to `getmyuid()` plus POSIX mode bits from `lstat()` (weaker; development/non-POSIX
only, not recommended in production). The skeleton bootstrap uses
`ConfigCache::loadIfFresh()`. Commands `config:cache`/`config:clear` are provided by the skeleton;
`APP_KEY` is read from the environment and intentionally never stored in the config cache.

## Environment variables in skeleton

Full template: [`skeleton/.env.example`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/.env.example).

| Variable | Default | Purpose |
|---|---|---|
| `APP_NAME` | `Renesans Skeleton` | Application name |
| `APP_ENV` | `production` | Environment (`production` enables `Secure` cookies) |
| `APP_DEBUG` | `false` | Debug flag |
| `APP_URL` | `http://localhost:8080` | Base URL for emails/WebAuthn origin |
| `APP_KEY` | unset (2FA/tokens fail closed) | Encryption secret for at-rest storage (`DatabaseTwoFactorStore`, `DatabaseTokenStore` encryption callbacks, >=32 chars); read from env, not cached; generate with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"` |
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
  stores (`Renesans\Encryption\EnvSecrets`/`JsonFileSecrets`). Set `APP_KEY` (>=32 chars) for 2FA
  secret encryption; without it 2FA storage fails closed.
- `Config`/`Env` are loaded once at boot; changing env variables at runtime does not reload them.
- `ConfigCache` is optional: it compiles the effective configuration into one JSON data file
  (never included/executed as PHP) with `0700`/`0600` ownership/permission checks, symlink
  rejection and `.env`/config freshness checks; legacy PHP caches are ignored and must be rebuilt.
  The skeleton bootstrap loads it via `ConfigCache::loadIfFresh()`; `Application` itself does not
  enable it automatically.
- `.env` loading does not override already-defined process environment variables.
- `ext-pcntl` is optional for `application`/`console`/`event-loop`; without it `HttpKernel::run()`
  runs without signal handlers and `onSignal()` throws `EventLoopException`.
- For multi-worker deployments, session/auth/rate-limit/cache state must live in shared Redis/SQL
  stores rather than local files or memory (see [Production](production.md)). The rate-limit
  provider fails closed on an implicit `memory` store in production, and `TwoFactorManager::create()`
  requires an explicit shared `TimeStepStoreInterface` (`InsecureTimeStepStoreException` otherwise).

Next: [Dependency injection](di.md), [HTTP server](http-server.md).
