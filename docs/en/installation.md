# Installation

Renesans is a monorepo of Composer packages `renesans/*` for PHP 8.6, licensed under **MIT**.
It is **API-only** (no template engine), and production deployment is supported only through the
built-in [`renesans/runtime`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/README.md) (no PHP-FPM/RoadRunner adapters).

## Requirements

- Docker and Docker Compose v2 (`docker compose`) — recommended for development and tests;
- `make`;
- a local PHP 8.6 CLI NTS only if you run outside Docker (with `openssl`, `sodium`, `sqlite3`,
  `inotify`, `mbstring` and Composer 2; `pcntl` is required for `Runtime`/`queue:work`/
  `schedule:work` graceful signals and optional for the core).

## Docker setup

```bash
cp .env.example .env
make up
make ps
make composer ARGS="install"
```

`make up` builds the `renesans/php:8.6` image from `docker/php/Dockerfile` (PHP 8.6 CLI NTS based
on `php:8.6-cli`, extensions including `curl`, `zip`, `intl`, `exif`, `gd`, `mbstring`, `pcntl`,
`posix`, `openssl`, `inotify`, `imagick`, `zstd`, `brotli`, `pcov`, plus Composer 2 and PIE) and
starts `php`, `postgres`, `mysql`, `mongo`, `redis`, `qdrant`, `manticore`.

Useful targets:

```bash
make php                       # bash in the php container (/app)
make logs SERVICE=php          # logs of one service
make test                      # PHPUnit (root suites)
make test-skeleton             # PHPUnit for skeleton/
make analyse                   # PHPStan level 8
make lint                      # php -l for all PHP files
make cs                        # PHP-CS-Fixer (dry-run)
make docs-api                  # regenerate docs/reference/api
make down                      # stop containers (volumes are kept)
```

The package graph has **76 packages** (`renesans/http` is a compatibility metapackage for `http-core` + `http-server`). Service providers, `ConsoleKernel` and application commands
live in `renesans/application-bindings` (`Renesans\Bindings\*`); the layer baseline in
`scripts/check-package-dependencies.php` is empty and `renesans/redis` is optional (`suggest`) in
15 packages. `ext-pcntl` is installed in the Docker image for graceful shutdown/signals, but it is
not a hard requirement of `application`/`console`/`event-loop`.

Each `packages/*` directory is registered in the root `composer.json` as a path repository, so
packages are available under their names without publishing:

```bash
make composer ARGS="require renesans/coroutine"
```

## Standalone application

`skeleton/composer.json` already configures path repositories to `../packages/*`:

```bash
cd skeleton
composer install
cp .env.example .env
# set APP_KEY (>=32 chars) for 2FA secret encryption and recovery pepper; without it 2FA fails closed
# for existing SQL databases run AuthSchema::upgrade($connection) and QueueSchema::upgrade()/create()
# (TOTP recovery codes use HMAC r1$ with pepper; legacy Argon2 hashes remain verifiable)
php bin/console migrate
php bin/console list
php bin/console serve
```

Check the server:

```bash
curl -i -H 'X-Request-Id: demo-1' http://127.0.0.1:8080/health
```

## Package versions

All 76 packages are on the `0.1.0` line (released 2026-12-31); post-release changes are tracked
in `[Unreleased]` ([`CHANGELOG.md`](https://github.com/ivlev-dev/renesans/blob/main/CHANGELOG.md)). Package manifests do not duplicate `version` and rely on
Semantic Versioning via Composer path/version resolution.

## Local PHP 8.6 (without Docker)

If PHP 8.6 is installed locally:

```bash
php scripts/generate-api-reference.php
php vendor/bin/phpunit packages/http/tests
php vendor/bin/phpstan analyse --memory-limit=1G packages/http
```

Note: Redis/Postgres/MySQL/Mongo/Qdrant/Manticore integration tests use
`Renesans\Testing\ServiceAvailability` and expect the corresponding services; they are skipped
when unreachable unless `RENESANS_TEST_REQUIRE_SERVICES=1` (CI) is set. Other service switches:
`RENESANS_TEST_SKIP_SERVICES=1|all|<list>`, `RENESANS_REQUIRE_EXTENSIONS=1`, `CI=true`.

## Next steps

- [Quickstart](quickstart.md)
- [Configuration and environment](configuration.md)
- [Production deployment](production.md)
- [Testing](testing.md)
