# renesans/rate-limit

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Ограничение частоты запросов: алгоритмы Fixed Window, Sliding Window и Token Bucket, хранилища InMemory и Redis, фасад `RateLimiter` и PSR-15 middleware.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/rate-limit":"0.1.0"}}}'
composer require renesans/rate-limit:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6, `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `renesans/http-message`, `renesans/security` (для `ClientIpRateLimitKeyResolver`). Старый FQCN `Renesans\Security\ClientIpRateLimitKeyResolver` сохранён как BC-алиас (`src/aliases.php`). `renesans/redis` опционален (`suggest`) — нужен только для `RedisRateLimitStore`. Провайдер вынесен в [`renesans/application-bindings`](../application-bindings/README.md).

## Быстрый старт

```php
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimiter;

$limiter = new RateLimiter(new InMemoryRateLimitStore());

$result = $limiter->attempt('login:203.0.113.5', maxAttempts: 5, decaySeconds: 60);

if ($result->isLimited()) {
    $retryAfter = $result->retryAfter;
}
```

Методы фасада:

- `attempt(string $key, int $maxAttempts, int $decaySeconds, RateLimitAlgorithm $algorithm = RateLimitAlgorithm::FixedWindow, int $cost = 1): RateLimitResult` — атомарно проверяет лимит и списывает `cost` попыток. Ключ `key` используется как итоговый ключ корзины.
- `attemptRule(RateLimitRule $rule, string $key): RateLimitResult` — итоговый ключ корзины равен `$rule->key . ':' . $key`.
- `check(...)` / `peek(...)` — возвращают результат без списания попыток (текущее состояние корзины; `allowed` показывает, прошла бы попытка с указанным `cost`).
- `checkRule(RateLimitRule $rule, string $key): RateLimitResult` — `peek` для правила.
- `remaining(...): int` — оставшееся количество попыток без списания.
- `clear(string $key): void` / `reset(string $key): void` — удаляют состояние ключа для всех алгоритмов.
- `getStore(): RateLimitStoreInterface`.

Конструктор: `new RateLimiter(RateLimitStoreInterface $store, ?Closure $clock = null)`, где `$clock` возвращает Unix-время в секундах (`int`). Если часы не переданы, используется часы хранилища (`InMemoryRateLimitStore` поддерживает инъекцию часов) или `time()`.

## Модели

### `RateLimitAlgorithm`

`FixedWindow`, `SlidingWindow`, `TokenBucket`.

### `RateLimitRule`

```php
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitRule;

$rule = new RateLimitRule(
    key: 'login',
    maxAttempts: 5,
    decaySeconds: 60,
    algorithm: RateLimitAlgorithm::SlidingWindow,
    cost: 1,
);
```

Все параметры валидируются: `key` не пустой, `maxAttempts >= 1`, `decaySeconds >= 1`, `cost >= 1`. Ошибки конфигурации — `InvalidRateLimitException` (наследник `InvalidArgumentException`).

### `RateLimitResult`

Readonly-объект с полями:

- `allowed: bool`, `limit: int`, `remaining: int` (`0 <= remaining <= limit`), `resetAt: int` (Unix-время сброса окна/полного восстановления), `retryAfter: int` (секунды, `0` если разрешено, `>= 1` если отклонено), `used: int`, `algorithm: RateLimitAlgorithm`, `key: string`.
- `isAllowed(): bool`, `isLimited(): bool`.
- `headers(bool $includeLegacy = false): array<string, string>`.

Заголовки:

- `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset` (Unix-время `resetAt`);
- `Retry-After` только для отклонённого результата;
- при `$includeLegacy = true` дополнительно `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset`.

Хелпер `RateLimitHeaders::build(RateLimitResult $result, bool $includeLegacy = false)` и `RateLimitHeaders::apply(ResponseInterface $response, array $headers)`.

Ошибки хранилища оборачиваются в `RateLimitStoreException` (наследник `RateLimitException` → `RuntimeException`).

## Алгоритмы

- **Fixed Window** — счётчик в фиксированных окнах, выровненных по Unix-эпохе: окно `floor(now / decaySeconds) * decaySeconds`, `resetAt` — конец окна. Отклонённая попытка не увеличивает счётчик.
- **Sliding Window** — журнал попыток (по одной записи на единицу `cost`), хранятся метки времени за последние `decaySeconds`. `resetAt` — время истечения самой старой активной попытки, `retryAfter` — время до освобождения хотя бы одной попытки.
- **Token Bucket** — ёмкость `maxAttempts`, скорость пополнения `maxAttempts / decaySeconds` токенов в секунду. Пополнение дробное, без потери точности при целочисленных метках времени. `remaining` — `floor(доступных токенов)`, `resetAt` — время полного восстановления корзины, `retryAfter` — время до накопления `cost` токенов. Отклонённая попытка не списывает токены.

Во всех алгоритмах `cost > 1` списывает несколько попыток за один вызов; если `used + cost > maxAttempts`, попытка отклоняется. Лимит `maxAttempts = 1` поддерживается.

## Хранилища

### `InMemoryRateLimitStore`

```php
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimiter;

$now = 1_700_000_000;
$store = new InMemoryRateLimitStore(static function () use (&$now): int {
    return $now;
});
$limiter = new RateLimiter($store);
```

Поддерживает все три алгоритма, инъекцию часов, `attempt`, `peek`, `clear`. Истёкшие записи очищаются лениво при обращении к ключу и периодически при обходе хранилища; дополнительно число активных ключей ограничено LRU-эвикцией (второй аргумент конструктора `maxKeys`, по умолчанию `10 000`). Sliding Window хранит агрегированный журнал меток времени (по одной записи на уникальную метку с счётчиком `cost`) с указателем на начало активного окна, поэтому добавление попытки при монотонном времени выполняется за O(1). `clear()` удаляет состояние ключа для всех алгоритмов. Подходит для тестов и одного процесса.

### `RedisRateLimitStore`

```php
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RedisRateLimitStore;
use Renesans\Redis\RedisClient;

$store = new RedisRateLimitStore(new RedisClient($redisOptions), 'renesans:rate_limit:');
$rule = new RateLimitRule('login', 5, 60, RateLimitAlgorithm::SlidingWindow);

$result = $store->attempt($rule, 'login:203.0.113.5');
```

Каждая операция атомарна и выполняется одним Lua-скриптом через `EVALSHA` с кешированием SHA-хэша скрипта и автоматическим fallback на `EVAL` при ошибке `NOSCRIPT`: Fixed Window — хэш `used`/`window`, Sliding Window — sorted set с `ZREMRANGEBYSCORE`/`ZADD`, Token Bucket — хэш `tokens`/`ts`. Ключи в Redis имеют вид `<prefix><algorithm>:<key>`, например `renesans:rate_limit:sliding:login:203.0.113.5`; для всех алгоритмов выставляется TTL. `clear('login:203.0.113.5')` удаляет ключи всех алгоритмов для указанного ключа.

Методы хранилища и `RateLimiter` поверх него следует вызывать внутри корутины — `RedisClient` требует корутинный контекст. Ошибки Redis (`ConnectionException`, `TimeoutException`, `CommandException` и др.) оборачиваются в `RateLimitStoreException` с исходным исключением в `getPrevious()`.

## Middleware

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitRule;

$middleware = new RateLimitMiddleware(
    $limiter,
    new RateLimitRule('login', 5, 60),
);
```

Конструктор:

```php
new RateLimitMiddleware(
    RateLimiter $limiter,
    RateLimitRule|array|callable $rule,
    callable|RateLimitKeyResolverInterface|null $keyResolver = null,
    ?callable $onExceeded = null,
    ?RateLimitMiddlewareOptions $options = null,
)
```

- `$rule` — правило, список правил или callable `fn (ServerRequestInterface $request): RateLimitRule|list<RateLimitRule>|null`. `null` означает «не лимитировать запрос» (handler вызывается без заголовков и без списания попыток).
- `$keyResolver` — callable `fn (ServerRequestInterface $request): string`, объект `RateLimitKeyResolverInterface` или `null` (по умолчанию `ClientIpKeyResolver`).
- `$onExceeded` — callable `fn (ServerRequestInterface $request, RateLimitResult $result): ResponseInterface`. Ответ callback дополняется заголовками `RateLimit-*` и `Retry-After`; прочие заголовки и тело сохраняются. Если callback не задан, возвращается `429` с `Content-Type: text/plain; charset=utf-8`, телом `Too Many Requests` и заголовками лимита.
- `$options` — `RateLimitMiddlewareOptions`.

Итоговый ключ корзины для правила: `options.keyPrefix . rule.key . ':' . resolvedKey` (по умолчанию `rate_limit:login:203.0.113.5`).

### Правила

```php
$middleware = new RateLimitMiddleware($limiter, [
    new RateLimitRule('login:ip', 5, 60),
    new RateLimitRule('login:global', 100, 60),
]);
```

При нескольких правилах все они проверяются последовательно (разрешённые списывают попытки). Если хотя бы одно правило отклонило запрос, возвращается `429` с заголовками первого отклонённого правила. Если все правила разрешили запрос, к ответу handler добавляются заголовки правила с наименьшим `remaining`. Callable-правило может возвращать один объект `RateLimitRule`, массив правил или `null`.

### Key resolver

По умолчанию используется `ClientIpKeyResolver`: берёт `REMOTE_ADDR` из server params, при отсутствии — `'unknown'`. Заголовкам `X-Forwarded-For` и `X-Real-IP` не доверяет. Доверенные прокси задаются явно:

```php
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\RateLimitMiddleware;

$middleware = new RateLimitMiddleware(
    $limiter,
    new RateLimitRule('api', 60, 60),
    new ClientIpKeyResolver(['10.0.0.1']),
);
```

Список доверенных прокси принимает IP-адреса и CIDR-диапазоны (IPv4 и IPv6). Если `REMOTE_ADDR` входит в доверенные прокси, `X-Forwarded-For` разбирается справа налево: невалидные адреса отбрасываются, доверенные прокси пропускаются, а клиентским считается первый недоверенный адрес справа. Подмена заголовка клиентом не влияет на результат, потому что прокси дописывает реальный адрес в конец цепочки. Если `REMOTE_ADDR` отсутствует или не является валидным IP, резолвер возвращает `'unknown'`.

`ClientIpKeyResolver` принимает второй аргумент `$headerMode` (по умолчанию `ClientIpResolver::HEADER_STRICT`, как и `ClientIpResolver`): при наличии нескольких семейств заголовков (`Forwarded`, `X-Forwarded-*`, `X-Real-IP`) заголовки не доверяются и используется `REMOTE_ADDR`; прежнего fallback на `X-Real-IP` при пустом `X-Forwarded-For` нет. При нескольких семействах от прокси укажите явно `new ClientIpKeyResolver($proxies, ClientIpResolver::HEADER_X_FORWARDED)` (или `HEADER_FORWARDED`/`HEADER_X_REAL_IP`), иначе клиентские IP для rate-limit будут неверны.

Готовые классы:

- `RateLimitKeyResolverInterface` — `resolve(ServerRequestInterface $request): string`.
- `CallableKeyResolver` — обёртка над callable, проверяет непустой строковый/целочисленный результат.
- `ClientIpKeyResolver` — IP клиента с опциональным списком доверенных прокси.
- `UserOrIpKeyResolver` — берёт идентификатор пользователя, иначе делегирует fallback-резолверу (по умолчанию `ClientIpKeyResolver`). Без собственного callback проверяет атрибут запроса `Renesans\Auth\AuthContext::class` (если класс существует и пользователь аутентифицирован), затем атрибут `user_id`, и возвращает `user:<id>`. Собственный callback: `new UserOrIpKeyResolver(fn (ServerRequestInterface $r): ?string => ...)`.

Пример с JWT/auth-контекстом (без жёсткой зависимости от пакета auth):

```php
use Renesans\Auth\AuthContext;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\UserOrIpKeyResolver;

$resolver = new UserOrIpKeyResolver(
    static function (ServerRequestInterface $request): ?string {
        $context = $request->getAttribute(AuthContext::class);

        return $context instanceof AuthContext && $context->isAuthenticated()
            ? $context->id()
            : null;
    },
);

$loginLimiter = new RateLimitMiddleware(
    $limiter,
    new RateLimitRule('login', 5, 300),
    $resolver,
);
```

### Опции

`RateLimitMiddlewareOptions` (readonly):

- `includeLegacyHeaders: bool = false` — добавлять `X-RateLimit-*`;
- `skipOptions: bool = false` — не лимитировать запросы с методом `OPTIONS`;
- `keyPrefix: string = 'rate_limit:'` — глобальный префикс ключей middleware;
- `onExceeded: callable|null = null` — обработчик `429`, если он не передан в конструктор middleware (приоритет у аргумента конструктора).

При разрешённом запросе middleware вызывает handler и добавляет/заменяет заголовки `RateLimit-*` (и `X-RateLimit-*` при опции), сохраняя статус, тело и остальные заголовки ответа. `Retry-After` добавляется только к ответу `429`.

## Сервис-провайдер

[`RateLimitServiceProvider`](../application-bindings/src/RateLimit/RateLimitServiceProvider.php) собирает хранилище, key resolver, опции, `RateLimiter` и `RateLimitMiddleware` из секции `rate_limit` (fallback: `rate_limits`, затем `auth.rate_limits`). Провайдер ленив и не переопределяет сервисы, уже зарегистрированные в контейнере; готовые объекты в `store`, `key_resolver`, `options`, `limiter`, `middleware` имеют приоритет.

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\Bindings\RateLimit\RateLimitServiceProvider;

$app = new Application(__DIR__, new Config([
    'rate_limit' => [
        'store' => 'memory', // 'memory' | 'redis' | 'service'/'database' | id сервиса | объект RateLimitStoreInterface
        // 'store' => [
        //     'driver' => 'redis',
        //     'prefix' => 'renesans:rate_limit:',
        //     'client' => RedisClient::class, // id сервиса, экземпляр или connection-массив
        //     // 'connection' => 'limits', // имя из redis.connections.<name>
        // ],
        'trusted_proxies' => ['10.0.0.0/8'],
        'key_resolver' => [
            'driver' => 'user_or_ip',
            'fallback' => ['driver' => 'client_ip', 'trusted_proxies' => ['10.0.0.0/8']],
        ],
        'key_prefix' => 'rate_limit:',
        'include_legacy_headers' => false,
        'skip_options' => false,
        // 'on_exceeded' => static fn (ServerRequestInterface $r, RateLimitResult $result): ResponseInterface => ...,
        'rules' => [
            [
                'key' => 'login',
                'max_attempts' => 5,
                'decay_seconds' => 60,
                'algorithm' => 'sliding_window', // fixed_window | sliding_window | token_bucket
                'cost' => 1,
            ],
            [
                'method' => 'POST',
                'path' => '/auth/login',
                'key' => 'auth-login',
                'max_attempts' => 5,
                'decay_seconds' => 60,
            ],
        ],
    ],
]), new Env());

$app->register(new RateLimitServiceProvider());
$app->boot();

$middleware = $app->get(RateLimitMiddleware::class);
```

- `store`: `memory` (`max_keys`), `redis` (`prefix`, `client`/`connection`, `redis`-subconfig, `pool`-опции), `database`/`sql` (id зарегистрированного SQL-хранилища, например `DatabaseRateLimitStore` из `renesans/auth-storage-rate-limit`, через `store.id`/`store.service`; либо `RateLimitStoreInterface` в DI), `service`/`container` (`id`), готовый объект или id зарегистрированного сервиса. В `production` неявный `memory` (когда `store`/`driver` не заданы) запрещён fail-closed: нужен общий store или явный opt-in `rate_limit.allow_implicit_memory => true` (явный `store => 'memory'` работает без флага). Созданный провайдером Redis-клиент закрывается при `Application::shutdown()`, переданный из контейнера — нет.
- `rules` — список правил, карта `'METHOD /path' => rule` или одиночное правило; правило можно задать объектом `RateLimitRule` или массивом (`key` по умолчанию для route-правила выводится из method/path, `max_attempts=5`, `decay_seconds=60`, `algorithm=fixed_window`, `cost=1`). Route-правила (`method`/`path`, `method='*'` — любой метод) сопоставляются с методом и точным путём запроса; можно также передать `rule` (одно правило/массив/callable/id сервиса) или `rule_resolver` (callable/id сервиса).
- `key_resolver`: `'client_ip'` (учитывает `trusted_proxies`), `'user_or_ip'` (`user_id_resolver`, `fallback`), массив с `driver` (`client_ip`, `user_or_ip`, `callable` + `resolver`, `service`/`container` + `id`), callable, объект `RateLimitKeyResolverInterface` или id сервиса. Для `client_ip`/`user_or_ip` невалидный прокси — `InvalidRateLimitException`.
- `options`: объект `RateLimitMiddlewareOptions` или ключи `include_legacy_headers`, `skip_options`, `key_prefix`, `on_exceeded` (callable или id сервиса). `clock` — callable/id сервиса, возвращающий Unix-время; `limiter`/`middleware` — готовые объекты. Регистрируются `RateLimitStoreInterface::class` (алиас на конкретное хранилище), `InMemoryRateLimitStore`/`RedisRateLimitStore`, `RateLimitKeyResolverInterface::class` (алиас на конкретный resolver), `ClientIpKeyResolver`/`UserOrIpKeyResolver`/`CallableKeyResolver`, `RateLimitMiddlewareOptions::class`, `RateLimiter::class`, `RateLimitMiddleware::class`. Ошибки конфигурации — `InvalidRateLimitException`.

Для провайдера требуются `renesans/application`, `renesans/config` и `renesans/di`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/rate-limit/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/rate-limit
```

Интеграционные тесты Redis используют хост `redis`, порт `6379`, БД `15` (переменные окружения `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DB`).
