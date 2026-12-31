# renesans/session

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Сессии для Renesans: PSR-7/PSR-15 middleware, объект `Session` с flash-данными и CSRF, менеджер с TTL/idle/absolute таймаутами, подписью cookie и хранилища `InMemory`, `File` и `Redis`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/session":"0.1.0"}}}'
composer require renesans/session:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Session\FileSessionStore;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

$options = new SessionOptions(
    secure: true,
    cookieLifetime: 0,
);

$store = new FileSessionStore(__DIR__ . '/var/sessions');
$manager = new SessionManager($store, $options);
$middleware = new SessionMiddleware($manager);
```

`SessionOptions::default()` возвращает production-настройки: `renesans_session`, `secure: true`, `httpOnly: true`, `sameSite: Lax`, `path: '/'`, `cookieLifetime: 0` (session cookie), `idleTimeout: 1800`, `absoluteTimeout: 86400`, `gcProbability: 2` (процент), `idBytes: 32` (64 hex-символа). Для локальной разработки по HTTP укажите `secure: false`.

## Session

[`Session`](src/Session.php) — объект текущего запроса.

- `id(): string` — идентификатор сессии (hex, по умолчанию 64 символа).
- `get(string $key, mixed $default = null): mixed`, `set(string $key, mixed $value): void`, `has(string $key): bool`, `remove(string $key): void`, `all(): array`, `clear(): void` — работа с данными. `clear()` очищает только пользовательские данные, не flash и не CSRF-токен.
- `push(string $key, mixed $value): void` — добавляет значение в массив; если ключ занят не массивом — `InvalidArgumentException`. `pull(string $key, mixed $default = null): mixed` — читает и удаляет значение.
- Ключи — непустые строки без `\0`. Значения — только скаляры (finite float), `null` и вложенные массивы; объекты, ресурсы, замыкания и бесконечные числа отклоняются с `InvalidArgumentException`.
- `csrfToken(): string` / `getCsrfToken(): string` — лениво генерирует 64 hex-символа из `random_bytes(32)` и сохраняет в сессии. `regenerateCsrfToken(): string` — выпускает новый токен. `validateCsrfToken(?string $token): bool` — constant-time сравнение через `hash_equals`, возвращает `false` для `null`, пустой строки и отсутствующего токена (токен при этом не создаётся).
- `regenerate(bool $destroyOld = true): void` — новый безопасный ID с сохранением данных; при `destroyOld: true` старый ID помечается к удалению при сохранении, при `false` старая запись остаётся. Защита от session fixation.
- `invalidate(): void` — очищает данные, flash и CSRF, создаёт новый ID и помечает старый к удалению. `destroy(): void` — помечает сессию уничтоженной и очищает данные.
- `isNew(): bool`, `isDirty(): bool`, `isDestroyed(): bool`, `isRegenerated(): bool`, `requiresCookie(): bool`.
- `getCreatedAt(): int`, `getLastActivityAt(): int`, `touch(?int $now = null): void` (обновляет `lastActivityAt` и помечает сессию изменённой), `touchActivity(?int $now = null): void` (обновляет только `lastActivityAt`, не выставляя `dirty`).
- `toStorage(): array` и `Session::fromStorage(string $id, array $payload, \Closure $clock, int $idBytes = 32): self` — сериализация и восстановление метаданных. Повреждённый payload даёт `InvalidSessionException`.
- `markPersisted(int $now): void` — вызывается менеджером после сохранения.

### Flash

Flash-данные живут один следующий запрос:

1. `flash('status', 'saved')` доступен сразу в текущем запросе через `getFlash()`/`hasFlash()`.
2. При `SessionManager::save()` вызывается `ageFlash()`: новые flash-значения становятся текущими и сохраняются в хранилище.
3. В следующем запросе `getFlash()` возвращает значение. Если запрос ничего не делает, при его сохранении flash исчезает. `reflash(?string $key = null)` / `keep(?string $key = null)` продлевают жизнь всем flash-значениям или одному ключу ещё на один запрос.
4. `allFlash(): array` возвращает объединённый набор (новые значения приоритетнее текущих).

## SessionOptions

[`SessionOptions`](src/SessionOptions.php) — `readonly`-класс с валидацией:

| Параметр | По умолчанию | Описание |
|---|---|---|
| `cookieName` | `renesans_session` | имя cookie (RFC 6265 token, проверяются префиксы `__Host-`/`__Secure-`) |
| `cookieLifetime` | `0` | `0` — session cookie без `Max-Age`/`Expires`; иначе секунды жизни cookie и подписи |
| `idleTimeout` | `1800` | бездействие до истечения сессии, сек |
| `absoluteTimeout` | `86400` | абсолютное время жизни с момента создания, сек; не меньше `idleTimeout` |
| `secure` | `true` | флаг `Secure`; `SameSite=None` требует `true` |
| `httpOnly` | `true` | флаг `HttpOnly` |
| `sameSite` | `SameSite::Lax` | `Lax`, `Strict`, `None` |
| `path` | `/` | путь cookie |
| `domain` | `null` | домен cookie |
| `partitioned` | `false` | флаг `Partitioned` |
| `signer` | `null` | `?CookieSigner` для HMAC-подписи ID в cookie |
| `gcProbability` | `2` | вероятность GC в процентах (0–100) |
| `idBytes` | `32` | размер случайного ID в байтах (16–64), hex-длина = `idBytes * 2` |

## SessionManager

[`SessionManager`](src/SessionManager.php): `new SessionManager(SessionStoreInterface $store, SessionOptions $options = new SessionOptions(), ?\Closure $clock = null)`. `$clock` возвращает unix timestamp и используется для тестируемого времени; `now(): int` доступен публично.

- `start(ServerRequestInterface $request): Session` — читает cookie через `CookieParser::fromRequest`, проверяет подпись (`CookieSigner::verify` с текущим временем) и формат ID. Мусорные cookie, отсутствующая или повреждённая запись в хранилище, а также истёкшие по idle/absolute таймаутам сессии не роняют запрос: старая запись уничтожается, создаётся новая сессия с новым ID. Новая сессия не пишется в хранилище до `save()`.
- `save(Session $session): ?Cookie` — при уничтоженной сессии удаляет записи и возвращает просроченную cookie (`value=''`, `Max-Age=0`, `Expires` epoch 0); после сохранения `markPersisted()` сбрасывает `destroyed` и фиксирует `isPersistedDestroyed()` (повторный `save()` не воскрешает удалённый ID). Для ротации сначала записывается новый ID, затем удаляются старые (ошибка записи не теряет старую сессию). `Session` удерживает per-session lock, взятый `SessionManager::start()` до `save()`/`release()`, поэтому параллельные запросы с одним ID сериализуются, а ожидающий запрос после ротации не может воскресить старый ID; старые lock-файлы/ключи очищаются штатно. Иначе удаляет старые ID после ротации, обновляет flash (`ageFlash()`), `lastActivityAt`, вычисляет TTL `min(idleTimeout, остаток absoluteTimeout)`. Если данные/flash/CSRF/ID не менялись и хранилище реализует `SessionStoreTouchInterface`, вызывается только `touch(id, ttl, lastActivityAt)` без полной перезаписи payload (TTL и activity обновляются на месте); для хранилищ без `touch` сохраняется прежнее поведение с `write()`. При изменениях payload пишется через `write()`. Cookie возвращается только для новой/ротированной/инвалидированной сессии; для обычной загруженной сессии возвращается `null`, чтобы не пересылать `Set-Cookie` каждый запрос. Cookie содержит все атрибуты из `SessionOptions`; при заданном `signer` значение подписывается с TTL `cookieLifetime`.
- `invalidate(Session $session): ?Cookie` — очищает данные, уничтожает старую запись, сохраняет новую сессию и возвращает cookie с новым ID.
- `destroy(Session $session): ?Cookie` — уничтожает запись и возвращает просроченную cookie для удаления.
- `gc(bool $force = false): int` — запускает `store->gc(absoluteTimeout)` с учётом `gcProbability`; `force: true` запускает GC всегда.
- `getOptions(): SessionOptions`, `getStore(): SessionStoreInterface`.
- `supportsUserRevocation(): bool`, `destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int` — отзывает все сессии пользователя через опциональный `SessionStoreUserInterface` (реализован `FileSessionStore`, `RedisSessionStore`, `InMemorySessionStore`); для legacy-store с методом `destroyForUser` используется duck-typing fallback, для остальных — предупреждение в `error_log` и `0`.

## SessionMiddleware

[`SessionMiddleware`](src/SessionMiddleware.php) реализует `Psr\Http\Server\MiddlewareInterface`:

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;

$manager = new SessionManager($store, $options);
$sessionMiddleware = new SessionMiddleware($manager);

$app = new class ($sessionMiddleware) implements RequestHandlerInterface {
    public function __construct(private readonly MiddlewareInterface $middleware)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->middleware->process($request, new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $session = SessionMiddleware::sessionFromRequest($request);
                $session?->set('visits', (int) $session->get('visits', 0) + 1);
                $session?->flash('notice', 'Привет');

                return new Response(200);
            }
        });
    }
};

$response = $app->handle($request);
```

- Сессия кладётся в атрибут запроса `Session::class`; `SessionMiddleware::sessionFromRequest($request): ?Session` безопасно достаёт её (или `null` при отсутствии/неверном типе).
- После успешного handler вызывается `manager->save($session)`; при наличии cookie заголовок `Set-Cookie` добавляется через `withAddedHeader`, существующие `Set-Cookie` сохраняются, точные дубли не добавляются.
- Совместимость с `CookieMiddleware`: если в запросе есть `CookieJar`, cookie сессии также кладётся в него; `CookieJar::applyTo` дедуплицирует заголовок, поэтому дублей нет.
- Если handler бросил исключение, сессия не сохраняется и `Set-Cookie` не выставляется; исключение пробрасывается дальше. Изменения в памяти не попадают в хранилище.
- В HTTP pipeline `HttpServer` превращает исключение в error-boundary `Response` с внутренним маркером; `SessionMiddleware` распознаёт его, не сохраняет сессию и не выставляет session-cookie, но пропускает ответ через остальные middleware, поэтому security headers, request-id, tracing и cookies других middleware (например, `CookieJar`) применяются и к `500`.
- GC в middleware автоматически не запускается: вызывайте `$manager->gc()` из приложения/планировщика или явно `$manager->gc(true)`.

## Хранилища

[`SessionStoreInterface`](src/SessionStoreInterface.php): `read(string $id): ?array`, `write(string $id, array $data, int $ttlSeconds): void`, `destroy(string $id): void`, `gc(int $maxLifetimeSeconds): int`.

Опциональный [`SessionStoreUserInterface`](src/SessionStoreUserInterface.php): `destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int` — удаляет все сессии, где в payload (`data[$sessionKey]` или верхнеуровневый `$sessionKey`) хранится указанный пользователь. Реализован всеми встроенными хранилищами; используется для отзыва сессий при password reset.

Опциональный [`SessionStoreLockInterface`](src/SessionStoreLockInterface.php): `acquireLock(string $id, string $token, int $ttlSeconds): bool`, `releaseLock(string $id, string $token): void` реализован всеми встроенными хранилищами (in-memory mutex-запись с TTL, file `flock` по lock-файлу, Redis `SET NX EX` + Lua release) и используется `SessionManager` для межзапросной блокировки. `SessionManager::release(Session)` освобождает блокировку при обработке ошибок. Idle/absolute таймауты проверяются в менеджере и для touch-хранилищ (по `lastActivityAt` из payload/заголовка).

Опциональный [`SessionStoreTouchInterface`](src/SessionStoreTouchInterface.php): `touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool` — продлевает TTL и обновляет activity-метаданные без перезаписи payload. Возвращает `false`, если запись отсутствует/не поддерживает быстрое обновление (тогда менеджер откатывается к полному `write()`). Реализации: `InMemorySessionStore`, `FileSessionStore`, `RedisSessionStore`.

### InMemorySessionStore

[`InMemorySessionStore`](src/InMemorySessionStore.php): `new InMemorySessionStore(?\Closure $clock = null)`. Хранит данные в памяти, учитывает TTL и время через `$clock`, поддерживает `gc()` (удаляет истёкшие и старше `maxLifetimeSeconds`), а также `clear()` и `count()` для тестов.

- `InMemorySessionStore` поддерживает `touch()`: обновляет `expiresAt`/`updatedAt` и `lastActivityAt` в записи без сериализации.
- Файл построен из фиксированного 46-байтного заголовка метаданных (`expiresAt`, `lastActivityAt`) и закодированного payload; `touch()` обновляет только заголовок in-place (`r+b`), не переписывая payload и не меняя inode. Для старых записей без заголовка `touch()` возвращает `false`, и менеджер переписывает файл в новом формате.

### FileSessionStore

[`FileSessionStore`](src/FileSessionStore.php): `new FileSessionStore(string $directory, ?\Closure $clock = null)`.

- Создаёт каталог с правами `0700`, проверяет доступность на запись.
- Файл на сессию: `<id>.session`, запись атомарная через временный файл и `rename`, права файла `0600`.
- ID допускаются только `[A-Za-z0-9_-]{1,128}`; path traversal (`..`, `/`, `\`, `\0`) в `read()` даёт `null`, в `write()`/`destroy()` — `InvalidSessionException`.
- Данные кодируются безопасным JSON-base64 кодеком (`SessionCodec`) только для скаляров и массивов; объекты отклоняются с `SessionStoreException`.
- Повреждённые/нечитаемые как payload файлы трактуются как отсутствующие и удаляются при чтении; `gc()` удаляет истёкшие, повреждённые и старые (по mtime/`maxLifetimeSeconds`) файлы.
- Ошибки I/O оборачиваются в `SessionStoreException`.

### RedisSessionStore

[`RedisSessionStore`](src/RedisSessionStore.php): `new RedisSessionStore(RedisClient $redis, string $prefix = 'renesans:session:', ?\Closure $clock = null)`.

- Ключ — `prefix . id`; значение — конверт v2: фиксированный заголовок метаданных (`expiresAt`, `lastActivityAt`) + payload; TTL выставляется через `SETEX`.
- `read()`/`write()`/`destroy()`/`gc()`/`touch()` вызывают методы `RedisClient` и выполняются внутри корутины (как и остальные Redis-пакеты); ошибки Redis оборачиваются в `SessionStoreException`.
- `touch()` атомарным Lua-скриптом проверяет заголовок v2, обновляет `expiresAt`/`lastActivityAt` через `SETRANGE` (payload не заменяется) и продлевает TTL через `EXPIRE`; для legacy-значений возвращает `false`, и менеджер откатывается к `SETEX` полного payload.
- `gc()` обходит ключи префикса через `SCAN MATCH`, читает их `GET` и удаляет `DEL` повреждённые и истёкшие (по `expiresAt` с учётом `$clock`) ключи; остальные ключи удаляет сам Redis по TTL.

## Исключения

- [`SessionException`](src/SessionException.php) — базовое `RuntimeException`.
- [`InvalidSessionException`](src/InvalidSessionException.php) — невалидный ID или повреждённые данные сессии.
- [`SessionStoreException`](src/SessionStoreException.php) — ошибки хранилища и кодирования.

## Сервис-провайдер

[`SessionServiceProvider`](../application-bindings/src/Session/SessionServiceProvider.php) собирает хранилище, опции, менеджер и middleware из секции `session`. Провайдер ленив: `register()`/`boot()` не создают каталоги и Redis-клиенты, тяжёлые объекты строятся при первом `get()`. Готовые объекты и сервисы из DI имеют приоритет: если `SessionStoreInterface`, `SessionOptions`, `SessionManager` или `SessionMiddleware` уже зарегистрированы в контейнере (или переданы объектом в `session.store`/`options`/`manager`/`middleware`), провайдер их не переопределяет.

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Session\SessionMiddleware;
use Renesans\Bindings\Session\SessionServiceProvider;

$app = new Application(__DIR__, new Config([
    'session' => [
        'driver' => 'file', // 'file' | 'memory' | 'redis'
        'directory' => dirname(__DIR__) . '/storage/sessions',
        'cookie_name' => 'renesans_session',
        'cookie_lifetime' => 0,
        'idle_timeout' => 1800,
        'absolute_timeout' => 86400,
        'secure' => true,
        'http_only' => true,
        'same_site' => 'lax', // 'lax' | 'strict' | 'none' или SameSite
        'cookie_path' => '/',
        'domain' => null,
        'partitioned' => false,
        'signer' => null, // CookieSigner, секрет или список секретов
        'gc_probability' => 2,
        'id_bytes' => 32,
        // 'clock' => static fn (): int => time(),
    ],
]), new Env());

$app->register(new SessionServiceProvider());
$app->boot();

$middleware = $app->get(SessionMiddleware::class);
```

- Отсутствие секции `session` использует defaults: `driver=file`, каталог `basePath/storage/sessions`, `SessionOptions::default()`. Относительный `directory` разрешается от `basePath()`. Поддерживается ключ `path` как алиас `cookie_path`.
- `session.store` может быть готовым `SessionStoreInterface`, id сервиса контейнера или массивом с `driver` (`file`/`memory`/`redis`); `session.driver` — строковый драйвер. Для Redis: `session.redis.prefix` (по умолчанию `renesans:session:`), `session.redis.client` (`RedisClient`, id сервиса или массив опций `RedisClient`) либо `session.redis.connection` (имя из `redis.connections.<name>` / `redis.<name>`); иначе берётся зарегистрированный `RedisClient::class` или корневая секция `redis`. Для клиента поддерживаются `pool`-опции (`max_connections`, `min_connections`, `max_idle`, `idle_timeout`, `acquire_timeout`). Созданный провайдером клиент закрывается при `Application::shutdown()`, переданный из контейнера — нет.
- Регистрируются `SessionStoreInterface::class` (алиас на конкретное хранилище), `FileSessionStore`/`InMemorySessionStore`/`RedisSessionStore`, `SessionOptions::class`, `SessionManager::class`, `SessionMiddleware::class`. Некорректная конфигурация — `SessionException`.

Для провайдера требуются `renesans/application`, `renesans/config` и `renesans/di` (для `Application`/`ServiceProviderInterface`).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/session/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/session
```
