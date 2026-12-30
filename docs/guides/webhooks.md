# Webhooks: подписи, SSRF-политика, ретраи и DLQ

Пакет: [`renesans/webhooks`](https://github.com/ivlev-dev/renesans/blob/main/packages/webhooks/README.md). Пространство имён
`Renesans\Webhooks`. Исходящие доставки основаны на PSR-18 (`renesans/http-client`),
интеграции с `renesans/application`, `renesans/events` и `renesans/queue` опциональны.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Webhooks\InMemoryWebhookDeliveryStore;
use Renesans\Webhooks\InMemoryWebhookStore;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\WebhookDeliveryPolicy;
use Renesans\Webhooks\WebhookDispatcher;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookSecret;

$store = new InMemoryWebhookStore();
$store->save(new WebhookEndpoint(
    id: 'billing',
    url: 'https://billing.example.com/webhooks/renesans',
    secret: WebhookSecret::generate(),
    events: ['order.*', 'invoice.paid'],
    headers: ['X-Environment' => 'production'],
));

$dispatcher = new WebhookDispatcher(
    store: $store,
    deliveryStore: new InMemoryWebhookDeliveryStore(),
    httpClient: new HttpClient(new HttpClientOptions(
        connectTimeout: 3.0,
        requestTimeout: 10.0,
        followRedirects: false,
        maxRedirects: 0,
        maxResponseBytes: 65536,
    )),
    policy: new WebhookDeliveryPolicy(maxAttempts: 4, baseDelaySeconds: 5, maxDelaySeconds: 3600),
    urlPolicy: new SafeWebhookUrlPolicy(),
);

$results = $dispatcher->dispatch('order.paid', ['order_id' => 42]);
```

Payload: `{"id":"<webhook-id>","event":"order.paid","created_at":1700000000,"data":{...}}`.
Заголовки: `Content-Type: application/json`, `User-Agent`, `X-Webhook-Id`,
`X-Webhook-Timestamp`, `X-Webhook-Signature: v1=<hex>`, `X-Webhook-Event` и пользовательские
заголовки endpoint'а.

## Модель, валидация и хранилища

- `WebhookEndpoint` — immutable (`withEnabled()`, `withSecret()`, `withEvents()`, `withHeaders()`,
  `withUrl()`, `withDescription()`): `id`, `url` (только `http`/`https`, без userinfo/fragment,
  нормализация scheme/host/порта), `WebhookSecret` (≥32 байта, `generate()` на `random_bytes`),
  wildcard-паттерны `events` (`user.*`, `*.paid`, `*`, `App\Events\*`), `enabled`, `headers`,
  `description`, timestamps.
- Запрещены заголовки `Host`, `Content-Type`, `Content-Length`, `Connection`,
  `Transfer-Encoding`, `Upgrade`, `Expect`, `TE`, `Trailer`, `Keep-Alive`, `Proxy-*`,
  `X-Webhook-*`; CR/LF/NUL в значениях отклоняются.
- `WebhookEventMatcher` валидирует имена/паттерны и сопоставляет `*` с любой
  последовательностью (без `**`, пустых сегментов и пробелов).
- `WebhookStoreInterface` (`save`, `find`, `delete`, `list`, `listByEvent`):
  `InMemoryWebhookStore` и `JsonFileWebhookStore` (атомарная запись temp → `chmod 0600` →
  rename под lock-файлом, каталог `0700`).
- `WebhookDeliveryStoreInterface` (DLQ): идемпотентный upsert по `delivery_id` (`save`),
  `find`, `listFailed`, `listDue`, `deleteFailed`, `count`; реализации
  `InMemoryWebhookDeliveryStore` и `JsonFileWebhookDeliveryStore`.

Секреты в JSON-файлах не шифруются (только права `0600`) — для production используйте
отдельное хранилище/шифрование или свой адаптер.

## SSRF-политика

`SafeWebhookUrlPolicy` основана на общем блоклисте
`Renesans\NetworkPolicy\IpAddressPolicy` (`renesans/network-policy`, используется также QUIC и
OIDC) и по умолчанию блокирует loopback/private/reserved/link-local/metadata
IPv4 и IPv6: IPv4 special-purpose ranges (`0/8`, `10/8`, `100.64/10`, `127/8`, `169.254/16`,
`172.16/12`, `192.0.0/24`, `192.0.2/24`, `192.31.196/24`, `192.88.99/24`, `192.168/16`,
`192.175.48/24`, `198.18/15`, `198.51.100/24`, `203.0.113/24`, `224/4`, `240/4`,
`255.255.255.255/32`) и IPv6 вне `2000::/3` (включая `::1`, `fc00::/7`, `fe80::/10`, `fec0::/10`,
`ff00::/8`, IPv4-mapped/translated, NAT64, 6to4, Teredo; внутри `2000::/3` — `2001::/23`,
`2001:db8::/32`, `2002::/16`, `2620:4f:8000::/48`, `3fff::/20`, `5f00::/16`), имена
`localhost`, `*.localhost`, `*.local`, `metadata.google.internal`, а для доменов резолвит A/AAAA
и блокирует URL при любом приватном/служебном адресе или ошибке DNS.

```php
use Renesans\Webhooks\SafeWebhookUrlPolicy;

$policy = new SafeWebhookUrlPolicy(
    allowPrivate: false,                         // true — только local dev/tests
    allowedHosts: ['hooks.example.com', '*.events.example.com'],
    resolveDns: true,
    // dnsResolver: fn (string $host): array => [...], // для тестов/кастомного DNS
);
$policy->isAllowed('https://hooks.example.com/hook'); // true
$policy->isAllowed('http://169.254.169.254/latest/meta-data'); // false
```

`allowed_hosts` действует даже при `allow_private=true`.

`allowPrivate: true` — только для локальной разработки/тестов: он разрешает private/loopback
адреса (но не игнорирует `allowed_hosts`), однако metadata/link-local/special-range диапазоны
блокируются всегда: `169.254.169.254`/`100.100.100.200`, `169.254/16`/`fe80::/10`, metadata
`fd00:ec2::254`, multicast/reserved, CGNAT, NAT64/IPv4-mapped metadata и запрещённые имена
`metadata*`/`instance-data`. DNS-ответы проверяются и при `allowPrivate: true`, а
connection-time фильтр (`WebhookAddressPolicyInterface::isAddressAllowed()`) не пропускает эти
диапазоны. Пустой DNS-ответ или исключение резолвера даёт `WebhookDnsResolutionException`.

Для защиты от DNS rebinding
`WebhookDispatcher` оборачивает `HttpClient` в производный клиент с `followRedirects: false`,
`maxRedirects: 0` и connection-time `addressFilter` (`WebhookAddressPolicyInterface::
isAddressAllowed()`): хост резолвится один раз, каждый IP проверяется, TCP-connect идёт на
проверенный литерал (IP pinning с сохранением `Host`/SNI). Произвольный PSR-18 клиент нужно
пометить `SafeWebhookHttpClientInterface` (обязан не следовать редиректам и возвращать `3xx`) или
явно разрешить небезопасный dev-флаг `allowUnsafeRedirectingClient: true`/конфиг
`webhooks.allow_unsafe_redirecting_client = true`; иначе `InvalidArgumentException`. Любой `3xx`
(и редирект внутри небезопасного клиента) считается ошибкой доставки и не преследуется;
дополнительно ограничивайте egress на сетевом уровне.

## Подпись и проверка входящих

`WebhookSigner` подписывает каноническую строку `"{webhookId}.{timestamp}.{raw_body}"` через
HMAC-SHA256 (заголовок `X-Webhook-Signature: v1=<hex>`), поэтому смена `X-Webhook-Id` делает
подпись невалидной:

```php
use Renesans\Webhooks\WebhookConsumerVerifier;
use Renesans\Webhooks\WebhookSigner;

$signer = new WebhookSigner();
$headers = $signer->headers($secret, $webhookId, $rawBody, $timestamp);
// ['X-Webhook-Id' => ..., 'X-Webhook-Timestamp' => ..., 'X-Webhook-Signature' => 'v1=...']

// Ротация секретов: принимаем старый и новый
$signature = $signer->signature([$newSecret, $oldSecret], $webhookId, $rawBody, $timestamp);

$replayStore = new Renesans\Webhooks\InMemoryWebhookReplayStore(); // общий Redis/SQL store для multi-worker
$verifier = new WebhookConsumerVerifier(
    [$newSecret, $oldSecret],
    tolerance: 300,
    replayStore: $replayStore, // опционально: WebhookReplayStoreInterface
);
$verifier->verify($rawBody, $headers);      // bool
$verifier->verifyOrFail($rawBody, $headers); // InvalidWebhookSignatureException
```

`verify()` использует `hash_equals`, проверяет числовой timestamp и окно
`abs(now - ts) <= tolerance` (по умолчанию 300 секунд), поддерживает несколько `v1=` сигнатур
через пробел и при наличии `replayStore` отклоняет повторный `webhookId` в пределах окна
(`WebhookReplayStoreInterface`; для multi-worker реализуйте общий backend, например Redis
`SET NX EX`/уникальный индекс в БД). `WebhookConsumerVerifier` ищет заголовки `X-Webhook-Id`,
`X-Webhook-Timestamp`, `X-Webhook-Signature` регистронезависимо (включая PSR-7 списки значений),
отклоняет отсутствующие/дублирующиеся заголовки и проверяет совпадение `id` JSON-payload с
`X-Webhook-Id`. Legacy-подпись без привязки ID (`"{timestamp}.{raw_body}"`) принимается только
явной опцией `new WebhookSigner(allowLegacySignatures: true)` — для миграции; по умолчанию
отклоняется.

## Доставка, повторы, DLQ и очередь

`WebhookDispatcher::dispatch($event, $data, $options)` синхронно доставляет всем включённым
подпискам. Опции: `webhookId`, `deliveryId`, `maxAttempts` (1–20).

- `2xx` — успех; запись DLQ удаляется.
- `408`, `429`, `5xx`, сетевые ошибки/таймауты (`ClientExceptionInterface`) и транзитные
  DNS-ошибки (`WebhookDnsResolutionException`: исключение резолвера/пустой ответ) — retryable;
  backoff `min(maxDelay, base * multiplier^(attempt-1))` с симметричным jitter ±`jitterRatio`.
- прочие `4xx`, `3xx`, заблокированный политикой URL/адрес — постоянная ошибка без повторов.
- `410 Gone` — постоянная ошибка + автоотключение endpoint'а (`disableEndpointOnGone`).

Внутри корутины пауза между попытками выполняется неблокирующим `Renesans\Coroutine\delay()`.
Вне корутины без явного `sleeper` retryable-ошибка не блокирует процесс, а сохраняется в DLQ как
non-terminal запись с `nextAttemptAt` (отложенное планирование; дальнейшие попытки — через
`retryFailed()` по расписанию).

Каждая неудачная попытка пишется в `WebhookDeliveryStoreInterface` (payload, attempts,
`nextAttemptAt`, `lastError`, `lastStatusCode`, snippet, `terminal`). После исчерпания попыток
запись остаётся в DLQ (`terminal=true`). `retryFailed(now?, limit?)` делает по одной попытке для
due-записей (вызывайте из cron/scheduler), `listFailed()`, `deleteFailed()` — просмотр/очистка.

```php
$results = $dispatcher->retryFailed(limit: 50);
foreach ($results as $result) {
    if (!$result->isSuccess()) {
        // $result->attempts, $result->statusCode, $result->nextAttemptAt, ...
    }
}
```

Очередь подключается через собственный порт `WebhookQueueInterface` (без зависимости на
`renesans/queue`):

```php
use Renesans\Webhooks\InMemoryWebhookQueue;
use Renesans\Webhooks\WebhookDeliveryJob;
use Renesans\Webhooks\WebhookDeliveryJobHandler;

$queue = new InMemoryWebhookQueue();
$jobs = $dispatcher->enqueue($queue, 'order.paid', ['order_id' => 42]); // только постановка job
$job = $queue->pop();
$result = (new WebhookDeliveryJobHandler($dispatcher))($job->toArray());

// Для renesans/queue:
// $registry->register(WebhookDeliveryJob::HANDLER, $handler);
```

`deliverJob()` продолжает счётчик попыток и не отправляет повторно job с `terminal`-записью.
`retryFailed()` выполняет по одной попытке для due-записей; фонового планировщика пакет не
запускает — вызывайте его из `renesans/scheduler`/cron. Тело ответа читается не более
`min(maxResponseBytes, responseSnippetBytes)` байт.

## События

`WebhookEventBridge` не зависит от `renesans/events`:

```php
use Renesans\Webhooks\WebhookEventBridge;

$bridge = new WebhookEventBridge($dispatcher);
$bridge($event); // event с name() и payload() (например, NamedEvent) или публичные свойства

$bridge = new WebhookEventBridge($dispatcher, static fn (object $e): array => [
    'order.paid',
    ['order_id' => $e->orderId],
]);
```

## ServiceProvider и конфиг

```php
// config/webhooks.php
return [
    'store' => ['driver' => 'json_file', 'path' => 'var/webhooks/endpoints.json'],
    'delivery_store' => ['driver' => 'json_file', 'path' => 'var/webhooks/deliveries.json'],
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
    'http_client' => null, // PSR-18 ClientInterface | id сервиса | null (свой HttpClient)
    'http' => ['connect_timeout' => 5.0, 'request_timeout' => 10.0],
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
    // 'clock' => callable | id сервиса
    // 'sleeper' => callable(int): void | id сервиса (по умолчанию coroutine delay/отложенный retry)
];
```

```php
// config/app.php
return [
    'providers' => [
        \Renesans\Bindings\Webhooks\WebhooksServiceProvider::class,
    ],
];
```

`WebhooksServiceProvider` живёт в `renesans/application-bindings` (namespace
`Renesans\Bindings\Webhooks`). Провайдер регистрирует `WebhookSigner`, `WebhookDeliveryPolicy`,
`WebhookStoreInterface`,
`WebhookDeliveryStoreInterface`, `WebhookUrlPolicyInterface`, `WebhookDispatcher`,
`WebhookEventBridge`, `WebhookDeliveryJobHandler`. Уже зарегистрированные в контейнере сервисы
(включая `Psr\Http\Client\ClientInterface`/`HttpClient::class`) не перезаписываются.
`endpoints` добавляются при `boot()` только если endpoint с таким `id` ещё отсутствует;
относительные `path` считаются от `Application::basePath()`. Свой `HttpClient` создаётся с
запретом редиректов, `maxResponseBytes` из политики и закрывается при `Application::shutdown()`.
Ошибки конфигурации — `Renesans\Webhooks\Exception\WebhookException`. Для произвольного
`http_client` без `SafeWebhookHttpClientInterface` требуется явный небезопасный dev-opt-in
`allow_unsafe_redirecting_client` в секции `webhooks`.

## Ограничения

- Повторные попытки внутри корутины неблокирующие (`delay`), вне корутины без явного `sleeper`
  откладываются через `nextAttemptAt` (одна попытка за вызов `retryFailed()`); фонового воркера
  и автоочистки DLQ нет. `WebhookDnsResolutionException` — транзитная retryable-ошибка.
- Нет шифрования секретов/payload в JSON-хранилищах (только `0600`).
- Для `HttpClient`/IP pinning закрывает TOCTOU DNS rebinding; при использовании
  `SafeWebhookHttpClientInterface`/`allowUnsafeRedirectingClient` гарантии pinning и запрета
  редиректов лежат на клиенте, поэтому дополнительно нужен сетевой egress-контроль.
- Внешний PSR-18 клиент должен реализовывать `SafeWebhookHttpClientInterface` (не следовать
  редиректам, возвращать `3xx`, задавать таймауты); иначе он отклоняется (кроме явного dev-флага).
- JSON-хранилища подходят для умеренных объёмов; для нагрузки реализуйте интерфейсы поверх
  БД/Redis.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Webhooks
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/webhooks
```
