# Сессии, cookies и CSRF

Пакеты: [`renesans/cookie`](../../packages/cookie/README.md),
[`renesans/session`](../../packages/session/README.md),
[`renesans/csrf`](../../packages/csrf/README.md).

## Cookies

```php
<?php

declare(strict_types=1);

use DateTimeImmutable;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieFormatter;
use Renesans\Cookie\CookieJar;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Cookie\CookieParser;
use Renesans\Cookie\CookieSigner;
use Renesans\Cookie\SameSite;

$cookie = new Cookie(
    'theme',
    'dark',
    expiresAt: new DateTimeImmutable('+1 hour'),
    maxAge: 3600,
    path: '/',
    secure: true,
    httpOnly: true,
    sameSite: SameSite::Lax,
);

$header = (new CookieFormatter())->build($cookie);
$parsed = (new CookieParser())->parseSetCookieHeader($header);

$jar = new CookieJar();
$jar->set($cookie);
$jar->remove('theme');
$response = $jar->applyTo($response);

$signer = new CookieSigner(['new-secret', 'old-secret']);
$signed = $signer->signCookie(new Cookie('session', 'user-42', secure: true), 3600);
$value = $signer->verifyCookie($signed);
```

`CookieMiddleware` создаёт свежий `CookieJar` в атрибуте запроса `CookieJar::class`, вызывает
handler и применяет jar к ответу (`CookieMiddleware::jarFromRequest($request)`). `CookieSigner`
использует HMAC-SHA256 и поддерживает ротацию ключей (первый — для подписи, остальные — для проверки).
`SameSite=None` и префиксы `__Host-`/`__Secure-` валидируются в `Cookie`.

## Сессии

```php
<?php

declare(strict_types=1);

use Renesans\Session\FileSessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

$options = new SessionOptions(
    cookieName: 'renesans_session',
    secure: false,
    cookieLifetime: 0,
    idleTimeout: 1800,
    absoluteTimeout: 86400,
    gcProbability: 2,
);

$manager = new SessionManager(new FileSessionStore(__DIR__ . '/var/sessions'), $options);
$middleware = new SessionMiddleware($manager);
```

Внутри handler:

```php
$session = SessionMiddleware::sessionFromRequest($request);

if ($session instanceof Session) {
    $visits = (int) $session->get('visits', 0) + 1;
    $session->set('visits', $visits);
    $session->flash('notice', 'Сохранено');
    $session->push('history', ['path' => $request->getUri()->getPath()]);

    $token = $session->csrfToken();
    $valid = $session->validateCsrfToken($providedToken);

    $session->regenerate();
    $session->invalidate();
}
```

Хранилища: `InMemorySessionStore`, `FileSessionStore` (атомарная запись, права `0600`),
`RedisSessionStore` (требует корутину). `SessionManager` проверяет idle/absolute таймауты, подпись
cookie (`SessionOptions::signer`), ротирует ID, удаляет старые записи и вызывает `gc()` только
явно (`$manager->gc()` или `gc(true)`). Если handler бросил исключение (в том числе когда
`HttpServer` преобразовал его в `500`/error-ответ), сессия не сохраняется и session-cookie не
выставляется; остальные middleware (security headers, cookies, request-id, tracing) применяются к
error-ответу.

## CSRF

Порядок middleware: `CookieMiddleware -> SessionMiddleware -> CsrfMiddleware -> handler`.

```php
<?php

declare(strict_types=1);

use Renesans\Cookie\CookieMiddleware;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Csrf\CsrfOptions;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

$sessions = new SessionManager($fileStore, new SessionOptions(secure: false));
$dispatcher = (new MiddlewareDispatcher($router))->withMiddleware(
    new CookieMiddleware(),
    new SessionMiddleware($sessions),
    new CsrfMiddleware(new CsrfOptions(
        headerName: 'X-CSRF-Token',
        fieldName: '_token',
        exceptPaths: ['/webhook', '/api/*'],
        acceptJsonToken: false,
    )),
);
```

В шаблоне формы токен выводится так:

```php
<?= Renesans\Csrf\CsrfMiddleware::hiddenInput($request) ?>
```

Для AJAX: заголовок `X-CSRF-Token: <token>` (приоритетнее тела формы). По умолчанию проверяются
`POST`, `PUT`, `PATCH`, `DELETE`; `GET`/`HEAD`/`OPTIONS`/`TRACE` проходят без проверки, а токен
становится доступен в атрибуте `CsrfToken::class` и через `CsrfMiddleware::tokenFromRequest($request)`.
При ошибке возвращается `403` (`Invalid CSRF token`), можно задать кастомный обработчик.

После успешного логина/2FA/смены привилегий ротируйте сессию и CSRF-токен:

```php
$session->regenerate();
$newToken = CsrfMiddleware::rotate($request);
```

`CsrfMiddleware::rotate()` вызывает `Session::regenerateCsrfToken()` и возвращает новый токен.

См. также [`packages/session/README.md`](../../packages/session/README.md) и
[`packages/csrf/README.md`](../../packages/csrf/README.md).
