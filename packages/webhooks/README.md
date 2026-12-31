# renesans/webhooks

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Production-oriented webhooks для Renesans: подписанные исходящие доставки, SSRF-политика URL,
повторы с экспоненциальным backoff и jitter, dead-letter хранилище, адаптеры очередей и проверка
входящих подписей.

Пространство имён: `Renesans\Webhooks`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/webhooks":"0.1.0"}}}'
composer require renesans/webhooks:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6, `psr/http-client`, `psr/http-message`, `renesans/http-client`,
`renesans/http-message`, `renesans/network-policy` (общая SSRF-политика IP-адресов).
Интеграция с `renesans/application` (`WebhooksServiceProvider`),
`renesans/events` (мост событий) и `renesans/queue` (обработчик job) опциональна и не входит в
жёсткие зависимости — пакеты перечислены в `suggest`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Webhooks\InMemoryWebhookDeliveryStore;
use Renesans\Webhooks\InMemoryWebhookStore;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\WebhookDeliveryPolicy;
use Renesans\Webhooks\WebhookDispatcher;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookSecret;
use Renesans\Webhooks\WebhookSigner;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;

$store = new InMemoryWebhookStore();
$store->save(new WebhookEndpoint(
    id: 'billing',
    url: 'https://billing.example.com/webhooks/renesans',
    secret: WebhookSecret::generate(),
    events: ['order.*', 'invoice.paid'],
    headers: ['X-Environment' => 'production'],
    description: 'Billing service',
));

$dispatcher = new WebhookDispatcher(
    store: $store,
    deliveryStore: new InMemoryWebhookDeliveryStore(),
    httpClient: new HttpClient(new HttpClientOptions(
        connectTimeout: 3.0,
        requestTimeout: 10.0,
        followRedirects: false,  // важно: редиректы не преследуем
        maxRedirects: 0,
        maxResponseBytes: 65536,
    )),
    policy: new WebhookDeliveryPolicy(maxAttempts: 4, baseDelaySeconds: 5, maxDelaySeconds: 3600),
    signer: new WebhookSigner(),
    urlPolicy: new SafeWebhookUrlPolicy(), // по умолчанию private/reserved заблокированы
);

$results = $dispatcher->dispatch('order.paid', ['order_id' => 42, 'amount' => 1999]);
```

Каждый запрос — `POST` с JSON:

```json
{
  "id": "3f1c...",
  "event": "order.paid",
  "created_at": 1700000000,
  "data": {"order_id": 42, "amount": 1999}
}
```

Заголовки: `Content-Type: application/json`, `User-Agent` (настраивается в политике),
`X-Webhook-Id`, `X-Webhook-Timestamp`, `X-Webhook-Signature: v1=<hex>`, `X-Webhook-Event` и
пользовательские заголовки endpoint'а.

## Модель и хранилища

- `WebhookSecret` — секрет минимум 32 байта без пробелов/управляющих символов;
  `WebhookSecret::generate()` создаёт 32 случайных байта (base64url). `reveal()` — явное
  раскрытие, `redacted()`/`__debugInfo()` скрывают значение.
- `WebhookEndpoint` (immutable, `with*` методы) — `id`, нормализованный `url` (только
  `http`/`https`, без userinfo и fragment, lowercase scheme/host, без default-порта),
  `secret`, список wildcard-паттернов `events` (`user.*`, `*.paid`, `*`, классы событий
  `App\Events\*`), `enabled`, пользовательские `headers`, `description`, `created_at`,
  `updated_at`.
- `WebhookEventMatcher` — валидация и сопоставление паттернов (`*` — любая
  последовательность символов). Пробелы, пустые сегменты, `**`, управляющие символы и переводы
  строк запрещены.
- `WebhookEndpoint` запрещает переопределять `Host`, `Content-Type`, `Content-Length`,
  `Connection`, `Transfer-Encoding`, `Upgrade`, `Expect`, `TE`, `Trailer`, `Keep-Alive`,
  `Proxy-*` и `X-Webhook-*` заголовки; значения не могут содержать CR/LF/NUL.
- `WebhookStoreInterface`: `save`, `find`, `delete`, `list`, `listByEvent` (только включённые
  подходящие endpoint'ы).
  - `InMemoryWebhookStore` — для тестов/одного процесса.
  - `JsonFileWebhookStore` — append-only NDJSON-журнал (`meta`/`put`/`delete` строки) с
    инкрементальным чтением и периодической компакцией (по умолчанию после `compactAfterOps`
    операций или при разрастании tombstone-строк; `compact()` доступен явно); temp + chmod
    `0600` + fsync + rename используется только для миграции legacy JSON и компакции, каждая
    запись — O(1) append под эксклюзивной блокировкой `.lock`. Права файла `0600`, каталог
    `0700`. Лимит по умолчанию `maxEndpoints=10000` (`null` отключает).
- `WebhookDeliveryStoreInterface` — DLQ/состояние неудачных доставок:
  `save` (идемпотентный upsert по `delivery_id`), `find`, `listFailed`, `listDue`,
  `deleteFailed`, `count`, `claim`. Реализации: `InMemoryWebhookDeliveryStore` и
  `JsonFileWebhookDeliveryStore` (append-only NDJSON-журнал, тот же формат и гарантии
  атомарности/`0600`).
  - `JsonFileWebhookDeliveryStore`: каждая попытка/доставка/claim/delete добавляет одну строку
    без перезаписи всего файла; legacy JSON-файл (`{"version":1,"deliveries":[...]}`)
    автоматически мигрирует в журнал при первом открытии/операции (атомарно, под lock).
    По умолчанию действуют `maxRecords=10000`, `terminalRetentionSeconds=604800` (7 дней,
    terminal-записи старше `updatedAt - retention` удаляются при `save()`; при превышении
    `maxRecords` сначала удаляются terminal-записи, затем самые старые), `compactAfterOps=1000`;
    явный `null` для `maxRecords`/`terminalRetentionSeconds` отключает соответствующее
    ограничение (BC-изменение: раньше оба лимита по умолчанию были `null`).
  - `JsonFileWebhookReplayStore` — append-only NDJSON replay-store для multi-process
    (`remember()` атомарно под lock, истёкшие записи удаляются, по умолчанию
    `maxEntries=100000`, `compactAfterOps=1000`; legacy `{"version":1,"seen":{...}}`
    мигрирует автоматически).
  - Повреждённая завершённая строка журнала (`\n`) даёт `WebhookStoreException` с указанием
    строки; оборванный хвост без `\n` (crash во время append) игнорируется при чтении и
    усекается под lock при следующей операции/записи.

Секреты в JSON-файлах хранятся в открытом виде — файл защищён только правами `0600`. Для
production используйте отдельное хранилище/шифрование (`renesans/encryption`, менеджер секретов)
или собственный адаптер `WebhookStoreInterface`.

## SSRF-политика

`SafeWebhookUrlPolicy` (реализует `WebhookUrlPolicyInterface`) по умолчанию fail-closed и использует общую
SSRF-политику `Renesans\NetworkPolicy\IpAddressPolicy`:

- разрешены только `http`/`https`, без userinfo/fragment;
- блокируются IPv4: `0.0.0.0/8`, `10/8`, `100.64/10` (CGNAT и Alibaba metadata),
  `127/8`, `169.254/16` (включая `169.254.169.254`), `172.16/12`, `192.0.0.0/24`,
  `192.0.2.0/24`, `192.31.196.0/24`, `192.88.99.0/24`, `192.168/16`, `192.175.48.0/24`,
  `198.18/15`, `198.51.100/24`, `203.0.113/24`, `224/4`, `240/4`, `255.255.255.255/32`;
- блокируются IPv6: всё вне `2000::/3` (включая `::/96`, `::ffff:0:0/96` (IPv4-mapped),
  IPv4-translated, NAT64, discard, `fc00::/7`, `fe80::/10`, `fec0::/10`, `ff00::/8`), а также
  внутри `2000::/3`: Teredo/benchmarking/ORCHID (`2001::/23`), documentation (`2001:db8::/32`,
  `3fff::/20`), `2002::/16`, `2620:4f:8000::/48`, `5f00::/16`;
- блокируются имена `localhost`, `*.localhost`, `*.local`, `metadata`, `metadata.goog`,
  `metadata.google.internal`, `instance-data`;
- для доменных имён (по умолчанию `resolve_dns=true`) резолвятся A/AAAA и **любой**
  приватный/служебный адрес блокирует URL; пустой/невалидный ответ DNS — блокировка;
- `allowed_hosts` — дополнительный allowlist (`example.com`, `*.example.com`), действует даже
  при `allow_private=true`;
- `allow_private=true` — только для локальной разработки/тестов: разрешает private/loopback
  адреса (но не allowlist), при этом metadata `169.254.169.254`/`100.100.100.200`,
  link-local `169.254/16`/`fe80::/10`, metadata `fd00:ec2::254`, multicast/reserved,
  CGNAT, NAT64/IPv4-mapped metadata и запрещённые имена `metadata*`/`instance-data` блокируются
  всегда; DNS-ответы проверяются и при `allow_private=true`, а connection-time фильтр
  (`isAddressAllowed`) не пропускает эти диапазоны.

Защита от redirect SSRF и DNS rebinding:

- `WebhookDispatcher` оборачивает переданный клиент в `Internal\WebhookHttpTransport`. Если это
  `Renesans\Http\Client\HttpClient`, диспетчер создаёт производный клиент с принудительно
  отключёнными редиректами (`followRedirects: false`, `maxRedirects: 0`) и connection-time
  фильтром адресов по `WebhookUrlPolicyInterface` (для `SafeWebhookUrlPolicy` реализован
  `WebhookAddressPolicyInterface::isAddressAllowed()`); исходный клиент пользователя не
  мутируется;
- `HttpClient` с `addressFilter` резолвит хост один раз, проверяет каждый полученный IP и
  подключается к уже проверенному адресу (IP pinning), сохраняя исходные `Host` и TLS
  `peer_name`/SNI. Это закрывает TOCTOU DNS rebinding между проверкой политики и connect;
- `WebhookDispatcher` считает любой `3xx` ошибкой доставки (`retryable=false`) и не следует
  `Location`; тест гарантирует отсутствие второго запроса на внутренний адрес;
- произвольный PSR-18 клиент не может быть принудительно переведён в non-redirecting режим
  этим пакетом, поэтому по умолчанию `WebhookDispatcher`/`WebhookHttpTransport` **отклоняют**
  (`InvalidArgumentException`) клиентов, которые не гарантируют non-redirecting поведение.
  Безопасны:
  - `Renesans\Http\Client\HttpClient` — оборачивается в производный клиент с
    `followRedirects: false`, `maxRedirects: 0` и pinning-фильтром;
  - любой PSR-18 клиент, реализующий маркер
    `Renesans\Webhooks\SafeWebhookHttpClientInterface`: он обязан не следовать редиректам
    внутри себя и возвращать `3xx` как есть (сам `WebhookHttpTransport` тоже реализует этот
    маркер). Для connection-time IP pinning реализуйте
    `Renesans\Webhooks\WebhookAddressFilteringHttpClientInterface` (`withAddressFilter()`);
    при `resolve_dns=false` без `allow_private=true` custom safe-клиент без address filtering
    отклоняется (fail-closed), чтобы не допустить DNS rebinding/SSRF;
- явный небезопасный dev-флаг `allowUnsafeRedirectingClient: true` (или конфиг
  `webhooks.allow_unsafe_redirecting_client => true`) разрешает передать произвольный PSR-18
  клиент без маркера. Это осознанный компромисс только для локальной разработки/тестов:
  внутренние редиректы такого клиента диспетчер не контролирует (возвращённые `3xx` всё равно
  отклоняются без повтора). В production используйте `HttpClient` или реализуйте
  `SafeWebhookHttpClientInterface`; дополнительно ограничьте egress на сетевом уровне
  (firewall/security groups).

`WebhooksServiceProvider` создаёт собственный `HttpClient` с `followRedirects: false`,
`maxRedirects: 0`; диспетчер дополнительно применяет pinning-фильтр.

## Подпись и проверка входящих

`WebhookSigner` использует HMAC-SHA256 от канонической строки
`"{webhookId}.{timestamp}.{raw_body}"` (ID привязан к подписи), формат заголовка `v1=<hex>`:

```php
use Renesans\Webhooks\WebhookConsumerVerifier;
use Renesans\Webhooks\WebhookSecret;
use Renesans\Webhooks\WebhookSigner;

$signer = new WebhookSigner();
$signature = $signer->sign($secret, $webhookId, $rawBody, $timestamp);
$headers = $signer->headers($secret, $webhookId, $rawBody, $timestamp);

// Приёмник: проверка подписи, тела, окна времени и replay-защиты
$verifier = new WebhookConsumerVerifier(
    secrets: [$newSecret, $oldSecret], // ротация: принимаем оба секрета
    tolerance: 300,
    replayStore: new JsonFileWebhookReplayStore('/var/lib/app/webhooks-replay.json'), // или shared Redis/DB
);
$verifier->verifyOrFail($rawRequestBody, $requestHeaders); // InvalidWebhookSignatureException
```

- `verify()` использует `hash_equals`, строго проверяет числовой timestamp и `abs(now - ts) <= tolerance`,
  поддерживает несколько `v1=` сигнатур через пробел (`signature(secrets: [...])`) и список
  секретов (ротация). Смена `X-Webhook-Id` делает подпись невалидной.
- `WebhookConsumerVerifier` ищет заголовки `X-Webhook-Id`, `X-Webhook-Timestamp`,
  `X-Webhook-Signature` регистронезависимо, поддерживает PSR-7 значения-списки, отклоняет
  отсутствующие/дублирующиеся/некорректные заголовки. Если JSON-payload содержит поле `id`, оно
  обязано совпадать с `X-Webhook-Id`. `verify()` возвращает `bool`, `verifyOrFail()` бросает
  `InvalidWebhookSignatureException`.
- Миграция со старой подписи (без ID): `new WebhookSigner(allowLegacySignatures: true)` временно
  принимает и legacy-строку `"{timestamp}.{raw_body}"`; по умолчанию legacy-подписи отклоняются.
- Replay/идемпотентность: `WebhookConsumerVerifier` fail-closed требует явный
  `WebhookReplayStoreInterface` (`replayStore:`) и отклоняет повторный `webhookId` в пределах
  окна `tolerance` (по умолчанию 300 c). Для multi-worker используйте общий backend:
  `JsonFileWebhookReplayStore` (локальная/разделяемая ФС с `flock`), Redis `SET NX EX` или
  уникальный индекс БД. `InMemoryWebhookReplayStore` защищает только один процесс: без
  явного `allowInMemoryReplayStore: true` он отклоняется (и отсутствие `replayStore` тоже),
  чтобы не давать ложную multi-worker replay-защиту; `allowInMemoryReplayStore: true`
  допустим только для dev/тестов/single-process. BC: ранее verifier по умолчанию создавал
  `InMemoryWebhookReplayStore`; теперь без store/флага конструктор бросает
  `InvalidArgumentException`.

## Доставка, ретраи и DLQ

`WebhookDispatcher::dispatch(event, data, options)` находит включённые подписки по событию,
сериализует payload один раз, подписывает каждый запрос текущим секретом endpoint'а и
синхронно доставляет с ретраями.

Опции: `webhookId` (явный id события), `deliveryId` (базовый id доставки; при нескольких
endpoint'ах добавляется `:<endpointId>`), `maxAttempts` (1–20).

Классификация результата (`DeliveryResult`):

- `2xx` — успех, запись DLQ для `deliveryId` удаляется;
- `408`, `429`, `5xx`, сетевые ошибки/таймауты (`ClientExceptionInterface`) и транзитные
  DNS-ошибки (`WebhookDnsResolutionException`: исключение резолвера/пустой DNS-ответ) — retryable;
- прочие `4xx`, `3xx` (редиректы не преследуются), заблокированный политикой URL/адрес — постоянная
  ошибка без повторов;
- `410 Gone` — постоянная ошибка; при `disableEndpointOnGone=true` endpoint автоматически
  отключается (`enabled=false`, `updated_at=now`).

`WebhookDeliveryPolicy`:

| Параметр | По умолчанию | Описание |
|---|---|---|
| `maxAttempts` | `4` | Попыток на доставку (1–20) |
| `baseDelaySeconds` | `5` | Базовая задержка перед повтором |
| `maxDelaySeconds` | `3600` | Потолок backoff |
| `multiplier` | `2.0` | Экспоненциальный множитель |
| `jitterRatio` | `0.2` | Симметричный jitter ±20% (0–1) |
| `timeoutSeconds` | `10.0` | Таймаут запроса для собственного HTTP-клиента провайдера |
| `maxResponseBytes` | `65536` | Лимит чтения/ответа (передаётся и в `HttpClientOptions`) |
| `responseSnippetBytes` | `512` | Сколько байт ответа сохранить в `response_snippet` |
| `disableEndpointOnGone` | `true` | Отключать endpoint при `410 Gone` |
| `userAgent` | `Renesans Webhooks/0.1` | `User-Agent` по умолчанию |

Каждая неудачная попытка сохраняется/обновляется в `WebhookDeliveryStoreInterface` (idempotent
upsert по `deliveryId`, `attempts`, `next_attempt_at`, `last_error`, `last_status_code`,
`last_response_snippet`, `terminal`, `payload`). Успех удаляет запись. По исчерпании попыток
или при постоянной ошибке запись помечается `terminal=true` и остаётся в DLQ для инспекции.

- `retryFailed(now, limit)` — выполняет по одной попытке для каждой due-записи
  (`next_attempt_at <= now`, `terminal=false`), обновляет backoff
  `delayForAttempt(attempt)`; при успехе удаляет запись. Вызывайте из cron/scheduler.
- `listFailed(limit)` / `deleteFailed(deliveryId)` — просмотр/очистка DLQ.
- `deliverJob(WebhookDeliveryJob)` — обработка job из очереди: продолжает счётчик попыток
  существующей записи, при `terminal`-записи повторно не отправляет запрос (идемпотентность).

Таймаут запроса применяется только к `HttpClient`, созданному провайдером из конфига
`webhooks.http`; при передаче собственного PSR-18 клиента настройте его таймауты и запрет
редиректов самостоятельно. Тело ответа читается не более `min(maxResponseBytes,
responseSnippetBytes)` байт и закрывается.

## Очередь без жёсткой зависимости

`WebhookQueueInterface::push(WebhookDeliveryJob $job, int $delaySeconds = 0): string` — порт для
любой очереди. `InMemoryWebhookQueue` — in-memory реализация (идемпотентна по `deliveryId`,
поддерживает `pop(now)`/`jobs()`/`count()`).

```php
$queue = new InMemoryWebhookQueue();
$jobs = $dispatcher->enqueue($queue, 'order.paid', ['order_id' => 42]); // HTTP не выполняется

$job = $queue->pop();
$handler = new WebhookDeliveryJobHandler($dispatcher);
$result = $handler($job->toArray()); // или $job->handle($dispatcher)
```

Для `renesans/queue` зарегистрируйте callable в `HandlerRegistry`:

```php
$registry->register(
    \Renesans\Webhooks\WebhookDeliveryJob::HANDLER, // 'webhooks.deliver'
    $app->get(\Renesans\Webhooks\WebhookDeliveryJobHandler::class),
);
```

`WebhookDeliveryJob` сериализуется `toArray()`/`fromArray()`; `WebhookDeliveryJobHandler::handle()`
принимает массив payload из очереди. Пакет не импортирует классы `renesans/queue`.

## Мост событий

`WebhookEventBridge` не зависит от `renesans/events`: он принимает любой объект события.

```php
$bridge = new WebhookEventBridge($dispatcher);

// Событие с name() и payload() (например, Renesans\Events\NamedEvent)
$bridge(new App\Events\UserCreated($id));

// Или свой экстрактор [eventName, data]
$bridge = new WebhookEventBridge($dispatcher, static fn (object $event): array => [
    'order.paid',
    ['order_id' => $event->orderId],
]);
```

По умолчанию имя берётся из `name()`, иначе — FQCN класса (например, `App\Events\OrderPaid`);
данные — из `payload()`, иначе публичные свойства объекта. `dispatchForEvent()` — прямая
делегация в диспетчер. Подписка в `EventDispatcher`:

```php
$events->listen('user.created', static fn (object $event) => $bridge($event));
```

## ServiceProvider и конфигурация

`WebhooksServiceProvider` реализует `Renesans\Application\ServiceProviderInterface` и
подключается опционально (как и другие провайдеры интеграции):

```php
// config/webhooks.php
return [
    'store' => [
        'driver' => 'json_file', // 'memory' (по умолчанию) | 'json_file'
        'path' => 'var/webhooks/endpoints.json',
    ],
    'delivery_store' => [
        'driver' => 'json_file',
        'path' => 'var/webhooks/deliveries.json',
    ],
    'endpoints' => [
        [
            'id' => 'billing',
            'url' => 'https://billing.example.com/webhooks/renesans',
            'secret' => getenv('WEBHOOK_BILLING_SECRET'),
            'events' => ['order.*', 'invoice.paid'],
            'enabled' => true,
            'headers' => ['X-Environment' => 'production'],
            'description' => 'Billing service',
        ],
    ],
    'http_client' => null, // HttpClient | SafeWebhookHttpClientInterface | id сервиса | null (свой HttpClient)
    'allow_unsafe_redirecting_client' => false, // только dev: разрешить PSR-18 клиент без маркера (небезопасно)
    'http' => [
        'connect_timeout' => 5.0,
        'request_timeout' => 10.0,
    ],
    'policy' => [
        'allow_private' => false,
        'resolve_dns' => true,
        'allowed_hosts' => [],
        // 'dns_resolver' => callable | id сервиса
    ],
    'retry' => [
        'max_attempts' => 4,
        'base_delay_seconds' => 5,
        'max_delay_seconds' => 3600,
        'multiplier' => 2.0,
        'jitter_ratio' => 0.2,
    ],
    'delivery' => [
        'timeout_seconds' => 10.0,
        'max_response_bytes' => 65536,
        'response_snippet_bytes' => 512,
        'disable_endpoint_on_gone' => true,
        'user_agent' => 'Renesans Webhooks/0.1',
    ],
    // 'clock' => callable | id сервиса (по умолчанию time())
    // 'sleeper' => callable(int): void | id сервиса (по умолчанию coroutine delay/отложенный retry)
];
```

Регистрируются ленивые singleton-сервисы: `WebhookSigner`, `WebhookDeliveryPolicy`,
`WebhookStoreInterface`, `WebhookDeliveryStoreInterface`, `WebhookUrlPolicyInterface`,
`WebhookDispatcher`, `WebhookEventBridge`, `WebhookDeliveryJobHandler`. Заранее
зарегистрированные в контейнере сервисы (включая `HttpClient::class` или
`Psr\Http\Client\ClientInterface`) не перезаписываются. `endpoints` из конфига добавляются в
store при `boot()` только если endpoint с таким `id` ещё отсутствует (состояние, изменённое в
рантайме, например автоотключение после `410`, сохраняется). Относительные `path`
разрешаются от `Application::basePath()`. Собственный `HttpClient` создаётся с
`followRedirects: false`, `maxRedirects: 0`, `maxResponseBytes` из политики и закрывается при
`Application::shutdown()`. Ошибки конфигурации бросают `WebhookException`.

## Исключения

`WebhookException` (базовый `RuntimeException`), `InvalidWebhookEndpointException`,
`InvalidWebhookSecretException`, `InvalidWebhookSignatureException`,
`WebhookUrlBlockedException`, `WebhookDnsResolutionException`, `WebhookStoreException`,
`WebhookDeliveryException`.

## Ограничения

- Внутри корутины пауза между попытками в `dispatch()`/`deliverJob()` использует
  неблокирующий `Renesans\Coroutine\delay`; вне корутины без явного `sleeper` retryable-ошибка
  сохраняется в DLQ как non-terminal с `next_attempt_at` (отложенное планирование), а не
  блокирует процесс. `retryFailed()` выполняет по одной попытке для due-записей; фонового
  планировщика пакет не запускает — используйте `renesans/scheduler`/cron для `retryFailed()`.
- DLQ/endpoint JSON-хранилища используют append-only NDJSON-журнал (O(1) append без полной
  перезаписи на попытку), кэш состояния по подписи/offset с инкрементальным дочитыванием и
  периодическую компакцию под `.lock`; `JsonFileWebhookDeliveryStore` по умолчанию ограничен
  `maxRecords=10000` и `terminalRetentionSeconds=604800` (7 дней) (BC-изменение: раньше
  по умолчанию было без лимитов; `null` отключает), `JsonFileWebhookStore` — `maxEndpoints=10000`.
  Для очень больших объёмов/мультихостов без общей ФС используйте адаптер поверх БД/Redis.
- `retryFailed()`/`deliverJob()` атомарно захватывают запись через
  `ClaimableWebhookDeliveryStoreInterface::claim()` (lease 300 c), поэтому конкурентные воркеры
  не отправляют один delivery дважды; доставка остаётся at-least-once.
- Нет шифрования секретов и payload в JSON-хранилищах на диске (только права `0600`).
- DNS pinning выполняется для `Renesans\Http\Client\HttpClient`; произвольный PSR-18 клиент
  должен реализовать `SafeWebhookHttpClientInterface` (не следовать редиректам) и для
  `resolve_dns=false` — `WebhookAddressFilteringHttpClientInterface`, либо использовать
  небезопасный `allowUnsafeRedirectingClient: true` (только dev). Пакет всегда отклоняет
  возвращённые `3xx`.
- `InMemoryWebhookReplayStore` живёт в пределах процесса; для нескольких воркеров нужен общий
  replay-store (`JsonFileWebhookReplayStore`, Redis/БД).
- JSON-хранилища рассчитаны на умеренный объём и локальную/разделяемую ФС с надёжным `flock`;
  для высоких нагрузок реализуйте интерфейсы хранилищ поверх БД/Redis.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Webhooks
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/webhooks
```
