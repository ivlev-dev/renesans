# Installation

Renesans is a monorepo of Composer packages `renesans/*` for PHP 8.6, licensed under **MIT**.
It is **API-only** (no template engine), and production deployment is supported only through the
built-in [`renesans/runtime`](../../packages/runtime/README.md) (no PHP-FPM/RoadRunner adapters).

## Requirements

- Docker and Docker Compose v2 (`docker compose`) — recommended for development and tests;
- `make`;
- a local PHP 8.6 CLI NTS only if you run outside Docker (with `pcntl`, `posix`, `openssl`,
  `sodium`, `sqlite3`, `inotify`, `mbstring` and Composer 2).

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
php bin/console migrate
php bin/console list
php bin/console serve
```

Check the server:

```bash
curl -i -H 'X-Request-Id: demo-1' http://127.0.0.1:8080/health
```

## Package versions

All packages are on the `0.1.0` line (see [`CHANGELOG.md`](../../CHANGELOG.md)); package manifests do
not duplicate `version` and rely on Semantic Versioning via Composer path/version resolution.

## Local PHP 8.6 (without Docker)

If PHP 8.6 is installed locally:

```bash
php scripts/generate-api-reference.php
php vendor/bin/phpunit packages/http/tests
php vendor/bin/phpstan analyse --memory-limit=1G packages/http
```

Note: Redis/Postgres/MySQL/Mongo/Qdrant/Manticore integration tests expect the corresponding
services; they are skipped when services are unreachable.

## Next steps

- [Quickstart](quickstart.md)
- [Configuration and environment](configuration.md)
- [Production deployment](production.md)
- [Testing](testing.md)
