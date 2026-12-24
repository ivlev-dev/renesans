# renesans/http-client

Корутиновый PSR-18 HTTP-клиент для Renesans: HTTP/1.1, HTTPS с ALPN (`h2` и fallback на `http/1.1`), h2c prior knowledge и `Upgrade: h2c` (включая запросы с телом), клиентский HTTP/2 Server Push, keep-alive и пул соединений, редиректы, таймауты и лимиты, gzip/deflate, потоковая отправка тел и ленивое чтение ответов. Работает внутри корутин и в синхронном режиме вне event loop.

Пространство имён: `Renesans\Http\Client`.

## Установка

```bash
composer require renesans/http-client
```

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Stream;
use function Renesans\Coroutine\async;

$loop = new EventLoop();
Loop::set($loop);

$client = new HttpClient(
    new HttpClientOptions(
        connectTimeout: 2.0,
        requestTimeout: 10.0,
        http2: true,
        h2c: true,
        defaultHeaders: ['Accept' => 'application/json'],
    ),
    $loop,
);

async(static function () use ($client): void {
    $response = $client->sendRequest(new Request(
        'POST',
        'http://127.0.0.1:8080/echo?x=1',
        ['Content-Type' => 'text/plain', 'X-Custom' => 'value'],
        new Stream('payload'),
    ));

    echo $response->getStatusCode(), ' HTTP/', $response->getProtocolVersion(), "\n";
    echo $response->getHeaderLine('Content-Type'), "\n";
    echo (string) $response->getBody(), "\n";
});

$loop->run();
$client->close();
Loop::reset();
```

Вне корутины (при остановленном event loop) тот же вызов работает в синхронном режиме:

```php
$client = new HttpClient(new HttpClientOptions(requestTimeout: 5.0));
$response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:8080/health'));

echo $response->getStatusCode();
$client->close();
```

## HttpClient

[`HttpClient`](src/HttpClient.php) реализует `Psr\Http\Client\ClientInterface`:

```text
new HttpClient(?HttpClientOptions $options = null, ?EventLoop $loop = null)
```

- `sendRequest(RequestInterface $request): ResponseInterface` — выполняет запрос, возвращает PSR-7 `ResponseInterface` (`Renesans\Http\Message\Response`).
- `getOptions(): HttpClientOptions`.
- `withOptions(HttpClientOptions $options): self` — создать независимый клиент с теми же event loop и новыми опциями (владелец — вызывающий код, нужно закрыть через `close()`).
- `HttpClientOptions::withRedirectsDisabled()` — копия опций с `followRedirects: false`, `maxRedirects: 0`.
- `HttpClientOptions::withAddressFilter(?callable $filter)` — копия опций с connection-time фильтром IP (`callable(string): bool`). При наличии фильтра host резолвится один раз, каждый полученный IP проверяется, и TCP-connect идёт на проверенный литерал (IP pinning с сохранением `Host` и TLS SNI/`peer_name`); отказ фильтра → `NetworkException`. Это защищает от DNS rebinding между предварительной проверкой URL и соединением.
- `setPushHandler(?callable $handler): self` и alias `onPush(?callable $handler): self` — обработчик клиентского HTTP/2 Server Push `callable(RequestInterface $pushedRequest, ResponseInterface $pushedResponse): void`; `null` очищает обработчик. Подробности в разделе [HTTP/2 Server Push](#http2-server-push-клиент).
- `close(): void` — закрывает пулы HTTP/1.1 и HTTP/2, отменяет таймеры, останавливает синхронного воркера.

Методы запроса: `GET`, `HEAD`, `PUT`, `DELETE`, `OPTIONS`, `TRACE` считаются идемпотентными — только они автоматически повторяются один раз при обрыве переиспользованного keep-alive-соединения (если тело можно перемотать). `POST`/`PATCH` и другие не повторяются.

## HttpClientOptions

[`HttpClientOptions`](src/HttpClientOptions.php) — все параметры readonly, проверяются в конструкторе:

| Опция | По умолчанию | Описание |
|-------|--------------|----------|
| `connectTimeout` | `5.0` | Таймаут установки соединения (включая TLS/ALPN), сек; `0.0` — без таймаута. Ограничивается общим дедлайном запроса. |
| `requestTimeout` | `30.0` | Общий дедлайн запроса, включая редиректы и ожидание тела ответа, сек; `0.0` — без таймаута. |
| `idleTimeout` | `30.0` | Время, после которого простаивающее соединение в пуле считается устаревшим и закрывается/не переиспользуется, сек. |
| `maxRedirects` | `10` | Максимум переходов по редиректам (`>= 0`); превышение — `TooManyRedirectsException`. |
| `followRedirects` | `true` | Следовать ли `301`, `302`, `303`, `307`, `308` автоматически. При `false` ответ возвращается как есть. |
| `maxHeaderBytes` | `65536` | Максимум заголовков ответа (и `MAX_HEADER_LIST_SIZE`/лимит блока заголовков в HTTP/2); превышение — `HttpClientException`. |
| `maxResponseBytes` | `16777216` | Максимум размера тела ответа; превышение — `HttpClientException`. |
| `decompress` | `true` | Добавлять автоматический `Accept-Encoding` (`gzip, deflate` и доступные `br`/`zstd`) и автоматически распаковывать `Content-Encoding: gzip`/`x-gzip`/`deflate`/`br`/`zstd`, включая списки кодировок. |
| `acceptEncoding` | `null` | `null` — автоматический `Accept-Encoding` из доступных кодеков; строка — явное значение заголовка; пустая строка отключает отправку `Accept-Encoding`. Явный заголовок в запросе/`defaultHeaders` имеет приоритет. |
| `keepAlive` | `true` | Переиспользовать соединения HTTP/1.1 и HTTP/2. При `false` клиент просит `Connection: close` в HTTP/1.1, а HTTP/2-соединение закрывает после ответа. |
| `maxIdleConnectionsPerOrigin` | `64` | Максимум простаивающих соединений на origin (схема+хост+порт); `0` отключает повторное использование пула. |
| `maxConnectionsPerOrigin` | `64` | Максимум одновременно открытых соединений на origin (активные + idle + устанавливаемые, включая HTTP/2); `0` — без лимита. При достижении лимита новые запросы ждут освобождения слота/появления idle-соединения; таймаут ожидания ограничен `requestTimeout`. |
| `maxConnectionsTotal` | `256` | Максимум одновременно открытых соединений глобально по всем origin; `0` — без лимита. При нехватке глобального слота может вытесняться самое старое idle-соединение. |
| `idleSweepInterval` | `10.0` | Интервал фонового sweep пула (сек); при простое idle-соединения с истёкшим `idleTimeout` закрываются по таймеру event-loop. `0` отключает периодический sweep (остаётся ленивая проверка при acquire). Таймер снимается при `close()` и когда idle-пул пуст. |
| `asyncDns` | `true` | Резолвить hostname асинхронно через `renesans/dns` до установки TCP-соединения (IP-литералы и `localhost` обрабатываются без DNS-запроса). При `false` используется системный резолвер ОС. |
| `dnsNameserver` | `null` | Nameserver для async DNS (`host`, `host:port`, `[ipv6]:port`). `null` — взять `nameserver` из `/etc/resolv.conf`; если адрес не найден, используется системный резолвер. |
| `dnsTimeout` | `2.0` | Таймаут одного DNS-запроса через `DnsClient`, положительное конечное число (сек). |
| `addressFilter` | `null` | `callable(string $ip): bool` для connection-time проверки IP и IP pinning. `null` — без фильтра (поведение прежнее). |
| `userAgent` | `'Renesans HttpClient/0.1'` | Значение `User-Agent`; `null` — не отправлять заголовок. Символы CR/LF запрещены. |
| `defaultHeaders` | `[]` | Заголовки по умолчанию: `array<string, string|list<string>>`; применяются, если запрос не задаёт заголовок явно. Имена и значения валидируются. |
| `verifyPeer` | `true` | Проверять сертификат HTTPS-сервера. |
| `verifyPeerName` | `true` | Проверять имя хоста в сертификате. |
| `allowSelfSigned` | `false` | Разрешить самоподписанный сертификат. |
| `caFile` | `null` | Путь к PEM-файлу CA. |
| `caPath` | `null` | Каталог с CA-сертификатами. TLS floor — 1.2+: `crypto_method` включает только `TLSv1.2 | TLSv1.3` (без даунгрейда). |
| `http2` | `true` | Включить HTTP/2: HTTPS через ALPN `h2` с fallback на HTTP/1.1, а для `http://` — h2c prior knowledge (`h2c`) или `Upgrade: h2c` (`h2cUpgrade`). При `false` всегда HTTP/1.1 и ALPN не запрашивается. |
| `h2c` | `false` | Для `http://` использовать HTTP/2 без TLS по prior knowledge (префейс `PRI * HTTP/2.0...` сразу после TCP-соединения). Имеет приоритет над `h2cUpgrade`; fallback на HTTP/1.1 не выполняется. |
| `h2cUpgrade` | `false` | Для `http://` при `http2: true` и `h2c: false` выполнить `Upgrade: h2c`: первый запрос на новом соединении (в том числе с телом) отправляется как HTTP/1.1 с `Connection: Upgrade, HTTP2-Settings`, `Upgrade: h2c` и `HTTP2-Settings`; при `101 Switching Protocols` клиент переключается на HTTP/2 на том же сокете. При обычном HTTP/1.1-ответе — прозрачный fallback на HTTP/1.1. |
| `bufferRequestBodies` | `false` | Полностью вычитать тело запроса в память до отправки. Даёт известный `Content-Length`, возможность retry и повторной отправки после редиректа для генераторов/неперематываемых потоков. |
| `responseBufferThreshold` | `8192` | Сколько байт тела ответа прочитать заранее перед возвратом ответа. Если тело завершилось в пределах порога — возвращается обычный буферный `Stream`; иначе — ленивый `ResponseBodyStream`. `0` — сразу ленивый ответ для незавершённых тел. |
| `http2Push` | `false` | Разрешить приём HTTP/2 Server Push. При `false` клиент объявляет `SETTINGS_ENABLE_PUSH=0`, а полученный `PUSH_PROMISE` считается ошибкой протокола. При `true` клиент объявляет `ENABLE_PUSH=1` и принимает pushed-потоки (вызывая push-обработчик, если он задан). |

Неконечные/отрицательные таймауты, `maxHeaderBytes < 1`, `maxResponseBytes < 1`, отрицательные лимиты и редиректы, `responseBufferThreshold < 0`, CR/LF в `User-Agent` и невалидные `defaultHeaders` отклоняются `InvalidArgumentException`. Нулевые значения лимитов/таймаутов допустимы, где это не противоречит ограничениям (`maxHeaderBytes`/`maxResponseBytes` — минимум `1`).

## HTTPS, ALPN и h2c

- TLS-соединения используют floor TLS 1.2+ (`TLSv1.2 | TLSv1.3`); ответы, содержащие одновременно
  `Transfer-Encoding` и `Content-Length`, отклоняются `ProtocolException` (и в HTTP/1.1, и в
  HTTP/2 reader). В HTTP/2 запросы с connection-specific заголовками (`connection`, `keep-alive`,
  `proxy-connection`, `transfer-encoding`, `upgrade`) и `TE` (кроме `te: trailers`) отклоняются.
- Для `https://` при `http2: true` соединение устанавливается с ALPN-протоколами `['h2', 'http/1.1']`.
  - Если сервер выбрал `h2`, клиент запускает HTTP/2-соединение: шлёт префейс, `SETTINGS`, обслуживает один и тот же сокет для параллельных потоков (мультиплексирование), учитывает `SETTINGS`/`PING`/`GOAWAY`/`RST_STREAM`, flow control и `WINDOW_UPDATE`. Ответ имеет версию протокола `2.0`.
  - Если сервер выбрал `http/1.1` (или не поддерживает ALPN), происходит прозрачный fallback на HTTP/1.1 поверх того же TLS-соединения.
  - При `http2: false` ALPN не запрашивается, используется HTTP/1.1.
- Для `http://` при `http2: true` и `h2c: true` клиент сразу открывает TCP и работает по HTTP/2 prior knowledge (без `Upgrade: h2c` и без fallback на HTTP/1.1). Если сервер h2c не поддерживает, запрос завершится ошибкой протокола/сети. `h2c: true` имеет приоритет над `h2cUpgrade: true`.
- Для `http://` при `http2: true`, `h2c: false` и `h2cUpgrade: true` клиент пытается выполнить `Upgrade: h2c` при первом запросе к origin на новом соединении (с телом и без):
  - Клиент отправляет HTTP/1.1-заголовки с `Connection: Upgrade, HTTP2-Settings`, `Upgrade: h2c` и `HTTP2-Settings: base64url(...)` (payload локальных `SETTINGS`, без padding), а для запроса с телом дополнительно отправляет тело — с `Content-Length` (если размер известен, в том числе при `bufferRequestBodies: true`) или `Transfer-Encoding: chunked` (если размер неизвестен), потоково, без полной буферизации, конкурентно с чтением ответа сервера. Большие тела поддерживаются.
  - При `HTTP/1.1 101 Switching Protocols` с `Connection: Upgrade` и `Upgrade: h2c` клиент переключается на HTTP/2 на том же сокете: шлёт префейс и `SETTINGS`, исходный запрос становится потоком `1` (поток считается локально завершённым — `localEnded=true`, так как тело уже отправлено), его ответ имеет версию `2.0`. Далее upgraded-соединение переиспользуется и мультиплексирует последовательные и параллельные потоки; при `GOAWAY` открывается новое соединение.
  - Если сервер вернул обычный HTTP/1.1-ответ (не `101`), происходит прозрачный fallback: ответ возвращается с версией `1.1`, соединение попадает в HTTP/1.1-пул (keep-alive, если сервер не закрыл его), а последующие запросы к этому origin переиспользуют его без повторных заголовков Upgrade. При раннем HTTP/1.1-ответе (до окончания отправки тела) клиент прекращает отправку и закрывает/отбрасывает такое соединение, не зависая на большом теле.
  - Поддержаны редиректы (тело переотправляется с учётом перематываемости и `bufferRequestBodies`), таймауты (`TimeoutException`) и большие потоковые тела. Если тело не перематывается и требуется повтор после редиректа — `RequestException`.
  - Невалидный `101` (неверная версия, отсутствует `Upgrade: h2c` или `Connection: Upgrade`) приводит к `HttpClientException`; обрыв соединения или `RST_STREAM`/`GOAWAY` для потока `1` — к `NetworkException` отдельно от `TimeoutException`.
- При `http2: false` отключаются все режимы HTTP/2 (ALPN `h2`, `h2c`, `h2cUpgrade`) — используется только HTTP/1.1.
- При `http2: true`, `h2c: false`, `h2cUpgrade: false` (значения по умолчанию) `http://` всегда HTTP/1.1.
- HTTPS требует расширения `openssl`; иначе `RequestException`.
- Параллельные запросы к одному origin в HTTP/2 мультиплексируются в одном соединении; при получении клиентского `GOAWAY` новые потоки открываются в новом соединении, а потоки выше `lastStreamId` отклоняются.

Пример настройки h2c Upgrade:

```php
<?php

declare(strict_types=1);

use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;

$client = new HttpClient(new HttpClientOptions(
    http2: true,
    h2c: false,
    h2cUpgrade: true,
    connectTimeout: 2.0,
    requestTimeout: 5.0,
));

$response = $client->sendRequest(new Request(
    'POST',
    'http://127.0.0.1:8080/data',
    ['Content-Type' => 'text/plain'],
    'payload',
));
echo $response->getProtocolVersion(), "\n";

$client->close();
```

## HTTP/2 Server Push (клиент)

При `http2Push: true` клиент сообщает серверу `SETTINGS_ENABLE_PUSH=1` и принимает pushed-потоки во всех режимах HTTP/2: h2c prior knowledge, h2c `Upgrade` и HTTPS с ALPN `h2`. По умолчанию `http2Push: false`: клиент объявляет `SETTINGS_ENABLE_PUSH=0`, а полученный `PUSH_PROMISE` считается ошибкой протокола (`HttpClientException`).

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;

$client = new HttpClient(new HttpClientOptions(
    http2: true,
    h2c: true,
    http2Push: true,
    connectTimeout: 2.0,
    requestTimeout: 5.0,
));

$client->setPushHandler(static function (RequestInterface $pushedRequest, ResponseInterface $pushedResponse): void {
    echo $pushedRequest->getUri()->getPath(), ' -> ', $pushedResponse->getStatusCode(), "\n";
});

$response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:8080/index'));
echo $response->getProtocolVersion(), "\n";

$client->close();
```

Поведение:

- `setPushHandler(?callable $handler): self` / alias `onPush(?callable $handler): self` задают обработчик `callable(RequestInterface $pushedRequest, ResponseInterface $pushedResponse): void`; `null` очищает обработчик.
- Обработчик вызывается после получения полного pushed-ответа. У `pushedRequest` и `pushedResponse` версия протокола `2.0`; URI запроса собирается из псевдозаголовков `:scheme`, `:authority` и `:path`; заголовки запроса и ответа доступны обычными методами PSR-7.
- Если обработчик не задан, pushed-потоки принимаются и отбрасываются, не ломая основной запрос.
- Исключение внутри обработчика изолируется и не ломает соединение и последующие запросы.
- Тело pushed-ответа буферизуется целиком (ограничено `maxResponseBytes`, превышение — `HttpClientException`) и декодируется по `Content-Encoding` при `decompress: true`; при ошибке декомпрессии pushed-ответ пропускается без разрыва соединения.
- Поддержаны `PUSH_PROMISE` с `CONTINUATION` (не более 32 последовательных `CONTINUATION`), несколько push-потоков, `RST_STREAM` (отмена push), `GOAWAY`, flow control и обновления окон.
- Одновременно принимается не более 16 активных push-потоков; лишние `PUSH_PROMISE` отклоняются `RST_STREAM(REFUSED_STREAM)` с сохранением состояния HPACK. Буферизация тела push ограничена 1 МиБ на поток и 4 МиБ суммарно; при превышении push-поток отменяется `RST_STREAM(CANCEL)` без роста памяти, а освобождение буфера уменьшает общий лимит.
- При `http2Push: false` `SETTINGS_ENABLE_PUSH=0`; если сервер всё равно пришлёт `PUSH_PROMISE`, соединение завершается ошибкой протокола `HttpClientException`.

## Keep-alive, пул и редиректы

- HTTP/1.1-соединения переиспользуются по origin при `keepAlive: true`, если ответ `HTTP/1.1`, не содержит `Connection: close` и клиент не запросил закрытие. HTTP/2-соединения переиспользуются для всех потоков origin до `GOAWAY`, ошибки или закрытия.
- Пул ограничивает число открытых соединений: `maxConnectionsPerOrigin` и `maxConnectionsTotal` учитывают активные, idle- и устанавливаемые соединения (включая HTTP/2). Запросы сверх лимита ожидают в корутине (FIFO-пробуждение по освобождению слота или появлению idle-соединения), слоты освобождаются при `discard()`/`close()`/ошибке подключения; `0` означает отсутствие лимита.
- Фоновый sweep по `idleSweepInterval` закрывает просроченные/закрытые/EOF idle-соединения и освобождает их слоты; таймер отменяется при `close()` и когда idle-пул становится пуст. `$all` не накапливает соединения: удалённые из пула/закрытые соединения удаляются из учёта.
- Асинхронный DNS: для hostname (кроме `localhost` и IP-литералов) `HttpClient` через `HostResolver`/`renesans/dns` резолвит A (при отсутствии — AAAA) и подключается уже к IP-адресу; при этом TLS-контекст сохраняет исходные `peer_name` и `SNI_server_name`, а заголовок `Host` строится из исходного URI. DNS-ответы кешируются/коалесцируются внутри `DnsClient`; DNS-клиент закрывается в `HttpClient::close()`. Если `dnsNameserver` не задан и в `/etc/resolv.conf` не найден nameserver, используется системный резолвер ОС.
- Устаревшее keep-alive-соединение, оборванное до получения первых байт ответа, повторяется один раз для идемпотентного метода с перематываемым телом. Для неидемпотентного метода или уже полученных байт ответа выбрасывается `NetworkException`.
- Тело ответа, которое не было прочитано/закрыто, удерживает соединение HTTP/1.1 или поток HTTP/2; чтобы вернуть соединение в пул, дочитайте тело или вызовите `close()` у потока тела. `close()` клиента закрывает все соединения пула.
- Редиректы (`followRedirects: true`): `Location` может быть абсолютным или относительным; ответ редиректа считывается/закрывается перед следующим запросом. Для `303`, а также `301`/`302` на `POST`, метод становится `GET`, тело и заголовки `Content-Type`/`Content-Length`/`Transfer-Encoding` удаляются. Для `307`/`308` (и прочих методов) тело переотправляется; если оно не перематывается и `bufferRequestBodies: false` — `RequestException`. При смене origin удаляются `Authorization`, `Proxy-Authorization`, `Cookie`, `Host` пересчитывается. Переход на схему кроме `http`/`https` — `RequestException`; отсутствие `Location` — возврат исходного ответа; превышение `maxRedirects` — `TooManyRedirectsException`.
- Конкурентные запросы к одному origin, одновременно открывающие HTTPS-соединение, коалесцируются (остальные ждут результат первого подключения).

## Таймауты и лимиты

- `requestTimeout` — единый дедлайн на весь вызов `sendRequest()`, включая все редиректы, ожидание заголовков и чтение тела ответа; на его превышение бросается `TimeoutException`.
- `connectTimeout` ограничивает только установку TCP/TLS-соединения и не может превысить оставшийся дедлайн запроса.
- Чтение тела ленивого ответа также контролируется дедлайном запроса: при просрочке — `TimeoutException`.
- `maxHeaderBytes` ограничивает стартовую строку/заголовки HTTP/1.1 и размер блока заголовков HTTP/2; `maxResponseBytes` — тело ответа (при известном `Content-Length` проверяется сразу, иначе по мере чтения). Нарушения дают `HttpClientException` (сетевые ошибки — `NetworkException`).
- Некорректная стартовая строка/заголовки/фреймы, преждевременный обрыв тела, битый `Content-Encoding` приводят к `HttpClientException`/`NetworkException`; информационные `1xx`-ответы пропускаются до финального.

## Сжатие

При `decompress: true` клиент добавляет к запросу автоматический `Accept-Encoding` (`gzip, deflate` плюс `br`/`zstd` при установленных расширениях; если заголовок не задан через `acceptEncoding`, вручную или в `defaultHeaders`) и распаковывает ответы с `Content-Encoding: gzip`, `x-gzip`, `deflate` (zlib и raw), `br`, `zstd` и их списками (кодировки декодируются в обратном порядке). Распаковка выполняется целиком до возврата ответа, включая ответы, которые иначе читались бы лениво при `responseBufferThreshold`: тело читается eagerly, все заголовки `Content-Encoding` удаляются, `Content-Length` пересчитывается под распакованное тело, а размер распакованного тела ограничен `maxResponseBytes`. При `decompress: false` автоматический заголовок не добавляется, тело и заголовки возвращаются как есть. Неизвестная кодировка оставляет тело и заголовки без изменений. Ошибка распаковки — `HttpClientException`.

## Потоковые запросы и ленивые ответы

### Отправка тела

Тело запроса читается потоково порциями (до 64 KiB) из PSR-7 `StreamInterface` по мере записи в сокет:

- если размер тела неизвестен (`getSize() === null`), в HTTP/1.1 используется `Transfer-Encoding: chunked`; в HTTP/2 тело отправляется `DATA`-фреймами с учётом `Content-Length`/окон потока;
- если известен `Content-Length`, клиент отправляет ровно столько байт; ранний конец потока — `RequestException`;
- тело читается с текущей позиции потока; `RequestBody` поддерживает генераторные PSR-7-обёртки (например `Renesans\Http\StreamingBody` из [`renesans/http`](../http/README.md)) и потоковые ресурсы, не загружая их в память;
- при `bufferRequestBodies: true` тело заранее полностью вычитывается в память, после чего может перематываться для повторов и редиректов;
- нечитаемый поток или ошибка чтения тела — `RequestException`.

Пример потокового тела (нужен пакет `renesans/http`):

```php
use Renesans\Http\StreamingBody;

$streamingBody = new StreamingBody(static function (): Generator {
    for ($i = 0; $i < 10; $i++) {
        yield str_repeat('x', 1024);
    }
});

$request = new Request('POST', 'http://127.0.0.1:8080/upload', [], $streamingBody);
```

### Получение тела

Перед возвратом ответа клиент читает до `responseBufferThreshold` байт тела:

- если тело уместилось в порог, возвращается обычный PSR-7 `Response` с буферным `Stream` (в том числе для ответов с `Content-Length <= threshold`, chunked и close-delimited);
- если тело больше порога, возвращается ленивый поток `ResponseBodyStream` (`StreamInterface`): данные читаются из соединения по мере вызовов `read()`/`getContents()`, без загрузки всего ответа в память. Поток не seekable/не writable, `getSize()` возвращает известный размер (из `Content-Length`) или `null`; `read()`/`getContents()` могут бросить `TimeoutException`/`NetworkException` при обрыве или просрочке дедлайна;
- `responseBufferThreshold: 0` возвращает ленивый поток сразу, как только получены заголовки;
- закрытие ленивого тела (`close()` или полное вычитывание) освобождает соединение/поток HTTP/2 обратно в пул; `HEAD` всегда имеет пустое тело;
- ответы, требующие распаковки, всегда читаются полностью eagerly независимо от порога.

```php
$response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:8080/large'));
$body = $response->getBody();
while (!$body->eof()) {
    $chunk = $body->read(8192);
    if ($chunk === '') {
        break;
    }
    echo $chunk;
}
```

## PSR-18-исключения

Все исключения реализуют `Psr\Http\Client\ClientExceptionInterface`:

- [`HttpClientException`](src/Exception/HttpClientException.php) — базовое (`extends RuntimeException`): ошибки протокола, превышение лимитов размера заголовков/тела, битый `Content-Encoding`, невалидная локация редиректа, невозможность завершить синхронный запрос.
- [`NetworkException`](src/Exception/NetworkException.php) — `extends HttpClientException implements NetworkExceptionInterface`, хранит исходный запрос (`getRequest()`): отказ соединения, DNS/подключение, обрыв соединения, ошибки TLS и сетевые ошибки сокета.
- [`TimeoutException`](src/Exception/TimeoutException.php) — `extends NetworkException` (тоже `NetworkExceptionInterface`): истёк `connectTimeout`/`requestTimeout`/дедлайн чтения тела.
- [`RequestException`](src/Exception/RequestException.php) — `extends HttpClientException implements RequestExceptionInterface`, `getRequest()`: неподдерживаемая/отсутствующая схема или host, HTTPS без OpenSSL, нечитаемое тело запроса, ранний конец тела при известном `Content-Length`, невозможность переотправить не перематываемое тело при редиректе, редирект на неподдерживаемую схему.
- [`TooManyRedirectsException`](src/Exception/TooManyRedirectsException.php) — `extends HttpClientException`: превышен `maxRedirects` (не является `NetworkException` и не предоставляет `getRequest()`).

## Синхронный режим

`sendRequest()` можно вызывать без корутины:

- Если event loop в этот момент не запущен (клиент создан с `Loop::get()` или переданным `$loop`, который ещё не крутится), клиент лениво создаёт внутреннего воркера-корутину и сам прокручивает цикл (`runOnce`) до завершения запроса. Так работают обычные CLI-скрипты и последовательные запросы.
- Если текущей корутины нет, но event loop уже выполняется (`$loop->isRunning()`), вызов бросает `LogicException` — запрос нужно выполнять внутри корутины (`async`/`await`).
- Синхронный воркер обрабатывает задачи через канал ёмкости 1; при переполнении очереди — `HttpClientException`. `close()` закрывает канал и останавливает воркера.
- Если цикл стал idle до завершения запроса, выбрасывается `HttpClientException`.
- В корутине `sendRequest()` асинхронно приостанавливает только текущую корутину, поэтому параллельные запросы через `async`/`await` идут конкурентно и для HTTP/2 мультиплексируются в одном соединении.

## Интеграция

- [`renesans/http-message`](../http-message/README.md) — PSR-7 `Request`/`Response`/`Stream`.
- [`renesans/http2`](../http2/README.md) — фреймы (включая `Frame::pushPromise()`), HPACK, `Settings` и control frames для HTTP/2-клиента.
- [`renesans/dns`](../dns/README.md) — корутиновый DNS-клиент (`DnsClient` с TTL-кешем и coalescing) для асинхронного резолвинга hostname в `HostResolver`.
- [`renesans/coroutine`](../coroutine/README.md), [`renesans/event-loop`](../event-loop/README.md) — `async`/`await`, `Channel`, `Future`, `Loop`.
- [`renesans/http`](../http/README.md) — совместимый сервер (HTTP/1.1, TLS с ALPN `h2`/`http/1.1`, h2c prior knowledge, `Upgrade: h2c`, `StreamingBody` для потоковых тел).
- Клиент не привязан к `renesans/http` и может использоваться как PSR-18-клиент в любом приложении Renesans.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/http-client/tests
```
