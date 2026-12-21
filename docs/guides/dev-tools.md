# Dev-инструменты: страницы ошибок, профайлер, debug toolbar и maintenance mode

Инструменты разработки и эксплуатации, которые не меняют production-поведение по умолчанию.

## Страницы ошибок (dev/production)

- `ErrorRendererInterface`, `ErrorRenderer`, `HtmlErrorRenderer`, `JsonErrorRenderer`
  (`Renesans\Http\Dev`).
- `HtmlErrorRenderer` формирует читаемую HTML-страницу в debug-режиме: класс/сообщение исключения,
  файл/строка, stack trace, method/path/query/route, безопасные заголовки запроса (значения
  `Authorization`, `Cookie`, паролей маскируются), Python-независимый snippet кода вокруг строки,
  request_id/trace_id. В production отдаётся безопасная страница без деталей и стектрейса.
- `JsonErrorRenderer` сохраняет контракт Problem Details для API/`Accept: application/json`
  (`application/problem+json`); в debug добавляет `trace`/`exception`, в production — нет.
- Все значения экранируются (XSS); секреты в заголовках/контексте не раскрываются.
- Включается через error handler/`HttpKernel` (`http.problem_details`, `http.error_renderer`,
  `app.debug`); `HttpServer::setProblemDetails()`/`setErrorDebug()` сохранены.

## Профайлер запросов и debug toolbar

Пакет `renesans/observability`, пространство имён `Renesans\Observability\Dev`:

- `Profiler` и `RequestProfile` (`token`, method/path/status, длительность, memory peak,
  request_id, trace_id, route/handler/middleware, SQL/HTTP/queue/log-события, safe config).
- `ProfilerOptions`: `enabled`, `debug`, `toolbar`, `maxEntries` (50), `ttlSeconds` (300),
  `maxSectionEntries` (100), `maxToolbarBodyBytes` (2 000 000), `config`, `middleware`, `cspNonce`.
- `ProfilerMiddleware` (PSR-15):
  - в production (`debug=false` или `enabled=false`) — no-op;
  - собирает профиль запроса, добавляет `X-Debug-Token`/`X-Request-Id`;
  - для HTML-ответов в debug внедряет компактный toolbar перед `</body>` (экранирование,
    опциональный CSP nonce), для JSON/streaming/сжатых ответов — только заголовки, тело не
    трогает;
  - сам обработчик профайлера (`/_profiler`, `/_profiler/{token}`) не профилируется.
- `ProfilerHandler` отдаёт JSON профиля по токену (`/_profiler/{token}`) только в debug-режиме,
  иначе `404`; подключайте его через роутер/сервер.
- `ProfileStoreInterface` + `InMemoryProfileStore` (LRU/по TTL, `maxEntries`) — профили живут в
  памяти воркера; для хранения между воркерами реализуйте свой store (Redis/БД).
- Коллекторы: `ProfilerCollectorInterface` (`recordSql`, `recordHttpRequest`,
  `recordQueueOperation`, `recordLog`), `Profiler::recordSql/recordHttpRequest/
  recordQueueOperation/recordLog/recordEvent`. Инструментация (`InstrumentedConnection`,
  `InstrumentedHttpClient`, `InstrumentedQueueDriver`) может передавать события в профайлер
  через коллектор/адаптер; без настройки профайлер просто не получит эти секции.

```php
use Renesans\Observability\Dev\InMemoryProfileStore;
use Renesans\Observability\Dev\Profiler;
use Renesans\Observability\Dev\ProfilerMiddleware;
use Renesans\Observability\Dev\ProfilerOptions;

$store = new InMemoryProfileStore(maxEntries: 50, ttlSeconds: 300);
$profiler = new Profiler($store);

$server->use(new ProfilerMiddleware(
    $profiler,
    new ProfilerOptions(debug: true, toolbar: true, config: ['app.env' => 'development']),
));
```

> Debug toolbar и профили содержат чувствительную диагностическую информацию. Никогда не
> включайте `debug`/`ProfilerMiddleware` в production; `ProfilerMiddleware` автоматически
> выключается при `debug=false`.

## Maintenance mode

`MaintenanceMode`, `MaintenanceMiddleware`, `MaintenanceOptions` (`Renesans\Http\Maintenance`):

```php
use Renesans\Http\Maintenance\MaintenanceMiddleware;
use Renesans\Http\Maintenance\MaintenanceMode;
use Renesans\Http\Maintenance\MaintenanceOptions;

$mode = MaintenanceMode::fromFlagFile(__DIR__ . '/storage/maintenance.flag');
$server->use(new MaintenanceMiddleware($mode, new MaintenanceOptions(
    retryAfter: 3600,
    allowIps: ['10.0.0.0/8'],
    trustedProxies: ['10.0.0.1'],
    secret: getenv('MAINTENANCE_SECRET') ?: null,
    exceptPaths: ['/health', '/health/*'],
    title: 'Service Unavailable',
    message: 'Идут технические работы. Повторите попытку позже.',
)));
```

- Включение/выключение: `MaintenanceMode::enable()/disable()`, `isEnabled()`, `flagFile()`
  (`fromFlagFile()`), `fromResolver(callable, enabled)` для внешнего состояния.
- Ответ: `503 Service Unavailable`, `Retry-After` (секунды или HTTP-date), `Cache-Control:
  no-store`, JSON Problem Details или HTML (по `Accept`), заголовок `X-Request-Id`/trace через
  общие middleware.
- Bypass: `allowIps` (IP/CIDR) с учётом `trustedProxies`, `exceptPaths` (по умолчанию
  `/health`, `/health/*`; проверяются и path, и `_route`), секрет (constant-time `hash_equals`)
  в `X-Maintenance-Secret`/query/cookie `maintenance_secret` (имена настраиваются).
- Upgrade-handshake также проходит через middleware и отклоняется на время обслуживания, если
  путь не исключён.
- В production секрет передавайте через env/секрет-хранилище, а не в query-строке логов.

## См. также

- [`http-api.md`](http-api.md) — ошибки, Problem Details, версии API.
- [`observability-logging.md`](observability-logging.md) — метрики, трейсинг, инструментация,
  health/readiness.
- [`production.md`](production.md) — production-чек-лист.
