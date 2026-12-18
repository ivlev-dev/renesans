# Установка и запуск окружения

Renesans — монорепозиторий Composer-пакетов `renesans/*` для PHP 8.6. Разработка и запуск
выполняются в Docker-контейнере `renesans/php:8.6`, поэтому PHP 8.6 на хосте не обязателен.

## Требования

- Docker и Docker Compose v2 (`docker compose`);
- `make`;
- порты наружу не публикуются: сервисы доступны внутри сети `renesans` по именам `postgres`,
  `mysql`, `mongo`, `redis`, `qdrant`, `manticore`.

## Первый запуск

```bash
cp .env.example .env
make up
make ps
make composer ARGS="install"
```

`make up` собирает образ `renesans/php:8.6` (PHP 8.6 CLI ZTS, расширения `curl`, `zip`, `intl`,
`exif`, `gd`, `mbstring`, `pcntl`, `posix`, `openssl`, `inotify`, `imagick`, `zstd`, `brotli`,
Composer 2 и PIE) и поднимает сервисы: `php`, `postgres`, `mysql`, `mongo`, `redis`, `qdrant`,
`manticore`.

Полезные команды:

```bash
make php                                  # bash в контейнере php (/app)
make logs SERVICE=php                     # логи одного сервиса
make test                                 # PHPUnit
make analyse                              # PHPStan level 8
make down                                 # остановить контейнеры (volumes сохраняются)
```

Корневой `composer.json` подключает каждый каталог `packages/*` как path-репозиторий, поэтому
пакеты доступны по именам `renesans/*` без публикации:

```bash
make composer ARGS="require renesans/coroutine"
```

## Запуск без Docker

Для автономного приложения вне монорепозитория понадобится PHP 8.6 CLI с расширениями
`sqlite3`, `pcntl`, `posix`, `openssl`, `mbstring`, `inotify` и Composer 2. В `skeleton/composer.json`
уже настроены path-репозитории `../packages/*`:

```bash
cd skeleton
composer install
cp .env.example .env
php bin/console list
```

## Готовый каркас приложения

В репозитории есть [`skeleton/`](../../skeleton/README.md) — приложение с консолью, SQLite,
миграцией, ORM-сущностью, HTTP-сервером с маршрутом `/health`, middleware и тестами.

```bash
docker compose exec -T php php skeleton/bin/console list
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/public/index.php
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

Проверка HTTP-сервера из другого терминала:

```bash
curl -i -H 'X-Request-Id: demo-1' http://127.0.0.1:8080/health
```

## Подключение пакетов вручную

Все пакеты имеют версию `0.1.0` и namespace `Renesans\<Package>`. Минимальный пример на
`Application` + `HttpKernel`:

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

Дальше:

- [Конфигурация, DI и консоль](config-di-console.md);
- [HTTP-сервер](http-server.md);
- [Dev-режим и автоперезапуск](dev-mode.md);
- [Production deployment](production.md);
- [Справочник по пакетам](../reference/packages.md).
