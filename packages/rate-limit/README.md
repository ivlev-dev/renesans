# renesans/rate-limit

Ограничение частоты запросов: алгоритмы Fixed Window, Sliding Window и Token Bucket, хранилища InMemory и Redis, фасад `RateLimiter` и PSR-15 middleware.

## Установка

```bash
composer require renesans/rate-limit
```

Требования: PHP 8.6, `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `renesans/http-message`, `renesans/redis`.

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

Поддерживает все три алгоритма, инъекцию часов, `attempt`, `peek`, `clear`. Истёкшие записи очищаются при обращении к ключу; `clear()` удаляет состояние ключа для всех алгоритмов. Подходит для тестов и одного процесса.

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

Каждая операция атомарна и выполняется одним Lua-скриптом через `EVAL`: Fixed Window — хэш `used`/`window`, Sliding Window — sorted set с `ZREMRANGEBYSCORE`/`ZADD`, Token Bucket — хэш `tokens`/`ts`. Ключи в Redis имеют вид `<prefix><algorithm>:<key>`, например `renesans:rate_limit:sliding:login:203.0.113.5`; для всех алгоритмов выставляется TTL. `clear('login:203.0.113.5')` удаляет ключи всех алгоритмов для указанного ключа.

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

Если `REMOTE_ADDR` входит в список доверенных прокси, берётся первый непустой адрес из `X-Forwarded-For`, иначе `X-Real-IP`, иначе `REMOTE_ADDR`.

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

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/rate-limit/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/rate-limit
```

Интеграционные тесты Redis используют хост `redis`, порт `6379`, БД `15` (переменные окружения `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DB`).
