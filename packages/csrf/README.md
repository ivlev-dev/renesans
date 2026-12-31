# renesans/csrf

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

CSRF-защита для Renesans: PSR-15 middleware поверх CSRF-токена сессии `renesans/session`, с проверкой заголовка и тела формы, исключениями по путям, кастомным обработчиком ошибок и хелперами для шаблонов.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/csrf":"0.1.0"}}}'
composer require renesans/csrf:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Пакет требует `renesans/session`, `renesans/http-message` и PSR-15. `renesans/auth` не требуется.

## Быстрый старт

Порядок middleware: cookie → session → csrf → handler. `CsrfMiddleware` читает `Session` из атрибута запроса, который выставляет `SessionMiddleware`, поэтому должен идти после неё.

```php
<?php

declare(strict_types=1);

use Renesans\Cookie\CookieMiddleware;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Csrf\CsrfOptions;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Session\FileSessionStore;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

$sessions = new SessionManager(
    new FileSessionStore(__DIR__ . '/var/sessions'),
    new SessionOptions(),
);

$dispatcher = (new MiddlewareDispatcher($handler))->withMiddleware(
    new CookieMiddleware(),
    new SessionMiddleware($sessions),
    new CsrfMiddleware(new CsrfOptions()),
);
```

По умолчанию защищаются `POST`, `PUT`, `PATCH`, `DELETE`. `GET`, `HEAD`, `OPTIONS`, `TRACE` и любые другие методы проходят без проверки; если сессия есть, в запрос добавляется актуальный токен (лениво генерируется при необходимости).

## Получение токена

В безопасном запросе middleware кладёт токен в атрибут `CsrfToken::class`. Достать его можно так:

```php
use Renesans\Csrf\CsrfMiddleware;

$token = CsrfMiddleware::tokenFromRequest($request);

$input = CsrfMiddleware::hiddenInput($request);
$inputWithCustomName = CsrfMiddleware::hiddenInput($request, 'csrf_token');
```

`hiddenInput()` экранирует имя и значение (`htmlspecialchars`, `ENT_QUOTES`). Вместо запроса можно передать `Session`:

```php
$token = CsrfMiddleware::tokenFor($session);
$input = CsrfMiddleware::hiddenInput($session);
```

Форма отправляет токен полем `_token`:

```html
<form method="post" action="/profile">
    <?= Renesans\Csrf\CsrfMiddleware::hiddenInput($request) ?>
    ...
</form>
```

AJAX/fetch передаёт токен заголовком `X-CSRF-Token`:

```js
await fetch('/api/items', {
    method: 'POST',
    headers: {
        'X-CSRF-Token': window.csrfToken,
        'Content-Type': 'application/json',
    },
    body: JSON.stringify({}),
});
```

Отдельный менеджер без middleware:

```php
use Renesans\Csrf\CsrfTokenManager;

$tokens = new CsrfTokenManager();
$token = $tokens->token($request);
$isValid = $tokens->verify($request, $providedToken);
$newToken = $tokens->regenerate($request);
```

`token()`, `regenerate()`, `session()` и `CsrfMiddleware::tokenFor()`/`rotate()` бросают `MissingSessionException`, если в запросе нет сессии. `verify()` в этом случае возвращает `false`.

## Проверка токена

Источники токена для защищённых методов:

1. Заголовок `headerName` (`X-CSRF-Token`, поиск регистронезависимый) — имеет приоритет. Если заголовок присутствует, тело не проверяется. Пустой заголовок — отказ.
2. Поле `fieldName` (`_token`) из `getParsedBody()` для `application/x-www-form-urlencoded` и `multipart/form-data`.
3. Сырое тело для `application/x-www-form-urlencoded`, если `getParsedBody()` вернул `null`.
4. JSON (`application/json` и `*+json`) — только при `acceptJsonToken: true`; поддерживаются `getParsedBody()` (массив или `stdClass`) и сырое JSON-тело.

Query-параметр `_token` не принимается. Если токен передан несколькими значениями (несколько заголовков, массив в поле) или полем не-строкой, запрос отклоняется. Проверка выполняется через `Session::validateCsrfToken()` (`hash_equals`), токен при ошибке не ротируется.

При отказе по умолчанию возвращается `403` с `Content-Type: text/plain; charset=utf-8` и телом `Invalid CSRF token`. Если на защищённый метод пришёл запрос без сессии, это тоже `403`. Токен и его значение в ответ не попадают.

Кастомный ответ:

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;

$middleware = new CsrfMiddleware(
    new CsrfOptions(),
    static function (ServerRequestInterface $request, ?string $providedToken, string $reason): ResponseInterface {
        return new Response(
            422,
            ['Content-Type' => 'application/json'],
            json_encode(['error' => 'csrf', 'reason' => $reason], JSON_THROW_ON_ERROR),
        );
    },
);
```

`reason` — одна из констант `CsrfMiddleware`: `REASON_MISSING_SESSION` (`missing_session`), `REASON_MISSING_TOKEN` (`missing_token`), `REASON_INVALID_TOKEN` (`invalid_token`), `REASON_AMBIGUOUS_TOKEN` (`ambiguous_token`). Обработчик обязан вернуть `ResponseInterface`, иначе бросается `CsrfException`.

## Исключения и пропуски

`exceptPaths` — список паттернов путей запроса:

- без `*` — точное совпадение (`/webhook` не пропускает `/webhook/extra`);
- со `*` — glob, где `*` соответствует любой последовательности символов, включая `/` (`/api/*` пропускает `/api/orders` и `/api/orders/1`, но не `/api`; `*` пропускает всё).

Паттерн должен начинаться с `/` или быть `*`. Для пропуска по произвольному условию используйте `skipWhen`:

```php
$options = new CsrfOptions(
    exceptPaths: ['/webhook', '/api/*'],
    skipWhen: static fn (ServerRequestInterface $request): bool => $request->getHeaderLine('X-Internal') === '1',
);
```

Пропущенные запросы не проверяются, но если сессия есть, токен в атрибут запроса всё равно добавляется.

## Интеграция с auth и логином

Пакет не зависит от `renesans/auth`. После успешного логина, 2FA или смены привилегий ротируйте CSRF-токен вместе с ID сессии:

```php
use Renesans\Csrf\CsrfMiddleware;

$session->regenerate();
$newToken = CsrfMiddleware::rotate($request);
```

`CsrfMiddleware::rotate($request)` вызывает `Session::regenerateCsrfToken()` и возвращает новый токен; старый токен сразу перестаёт приниматься. Вызовите ротацию внутри обработчика логина/2FA после успешной проверки учётных данных (и после того, как текущий запрос уже прошёл CSRF-проверку middleware). В HTML-ответе или редиректе передайте клиенту новый токен, например через `CsrfMiddleware::tokenFromRequest()` в следующем GET-запросе или в теле ответа.

`Session::invalidate()` уже очищает CSRF-токен, так что после выхода из аккаунта новый токен будет сгенерирован лениво.

## CsrfOptions

`CsrfOptions` — `readonly`-класс с валидацией в конструкторе.

| Параметр | По умолчанию | Описание |
|---|---|---|
| `headerName` | `X-CSRF-Token` | имя HTTP-заголовка (RFC token, поиск регистронезависимый) |
| `fieldName` | `_token` | имя поля формы/JSON |
| `protectedMethods` | `['POST', 'PUT', 'PATCH', 'DELETE']` | защищаемые методы, верхний регистр, уникальные, не пустой список |
| `exceptPaths` | `[]` | точные пути или glob-паттерны с `*` |
| `skipWhen` | `null` | `?\Closure(ServerRequestInterface): bool`; `true` — пропустить проверку |
| `acceptJsonToken` | `false` | принимать `fieldName` из JSON (`application/json`, `*+json`) |
| `failureStatusCode` | `403` | статус ответа по умолчанию (400–599) |
| `failureMessage` | `Invalid CSRF token` | текст ответа по умолчанию |

## Сервис-провайдер

[`CsrfServiceProvider`](../application-bindings/src/Csrf/CsrfServiceProvider.php) регистрирует `CsrfOptions`, `CsrfTokenManager` и `CsrfMiddleware` из секции `csrf`. Отсутствие секции даёт `CsrfOptions::default()`. Провайдер ленив и не переопределяет сервисы, уже зарегистрированные в контейнере; объекты `csrf.options`, `csrf.manager`, `csrf.middleware` также имеют приоритет над конфигом.

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Bindings\Csrf\CsrfServiceProvider;
use Renesans\Http\Message\Response;

$app = new Application(__DIR__, new Config([
    'csrf' => [
        'header_name' => 'X-CSRF-Token',
        'field_name' => '_token',
        'protected_methods' => ['POST', 'PUT', 'PATCH', 'DELETE'],
        'except_paths' => ['/webhook', '/api/*'],
        // 'skip_when' => static fn (ServerRequestInterface $request): bool => ...,
        'accept_json_token' => false,
        'failure_status_code' => 403,
        'failure_message' => 'Invalid CSRF token',
        // 'failure_handler' => callable|id сервиса, возвращающий ResponseInterface
    ],
]), new Env());

$app->register(new CsrfServiceProvider());
$app->boot();

$middleware = $app->get(CsrfMiddleware::class);
```

- Ключи `csrf.*` соответствуют параметрам `CsrfOptions`: `header_name`, `field_name`, `protected_methods`, `except_paths`, `skip_when` (callable или id зарегистрированного callable-сервиса), `accept_json_token`, `failure_status_code`, `failure_message`.
- `csrf.failure_handler` — callable `(ServerRequestInterface, ?string $providedToken, string $reason): ResponseInterface` или id зарегистрированного callable-сервиса. Валидация значений выполняется при первом `get()`; ошибки конфигурации — `CsrfException`.
- Регистрируются `CsrfOptions::class`, `CsrfTokenManager::class`, `CsrfMiddleware::class` (синглтоны). Для провайдера требуются `renesans/application`, `renesans/config` и `renesans/di`.

## Исключения

- `CsrfException extends RuntimeException` — базовое исключение пакета.
- `MissingSessionException extends CsrfException` — сессия отсутствует в запросе (`CsrfTokenManager`, `CsrfMiddleware::tokenFor()`, `rotate()`).
- Middleware сам не бросает исключений при невалидном токене или отсутствии сессии — возвращает ответ (по умолчанию `403`). Исключение `CsrfException` возможно, если кастомный `failureHandler` вернул не `ResponseInterface` или не удалось создать объект токена.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Csrf
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/csrf
```
