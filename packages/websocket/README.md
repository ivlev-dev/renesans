# renesans/websocket

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

WebSocket-сервер и клиент по RFC 6455 поверх `renesans/http` и `renesans/server`: рукопожатие, фрагментация, ping/pong, close-коды, subprotocols, лимиты.

Пространство имён: `Renesans\WebSocket`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/websocket":"0.1.0"}}}'
composer require renesans/websocket:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт (сервер)

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;
use Renesans\WebSocket\WebSocketServer;

$http = new HttpServer('127.0.0.1:8080');
$ws = new WebSocketServer(new WebSocketOptions(
    maxFrameBytes: 1_048_576,
    maxMessageBytes: 16_777_216,
    subprotocols: ['chat', 'v2'],
    autoPong: true,
));

$ws->attach($http); // регистрирует upgrade-обработчик 'websocket'

$ws->onConnection(static function (WebSocketConnection $connection): void {
    $request = $connection->getRequest();     // PSR-7 ServerRequestInterface
    $subprotocol = $connection->getSubprotocol();

    while (($message = $connection->receive()) !== null) {
        if ($message->isText()) {
            $connection->sendText($message->payload);
        } else {
            $connection->sendBinary($message->payload);
        }
    }
});

$http->start();
Loop::run();
```

Клиент (должен вызываться внутри корутины; поддерживаются `ws://` и `wss://` с TLS 1.2+):

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\Loop;
use Renesans\WebSocket\WebSocketClient;
use Renesans\WebSocket\WebSocketOptions;
use function Renesans\Coroutine\async;

async(static function (): void {
    $client = WebSocketClient::connect(
        'ws://127.0.0.1:8080/echo?x=1',
        headers: ['Authorization' => 'Bearer token'],
        options: new WebSocketOptions(subprotocols: ['chat']),
        timeout: 2.0,
    );

    $client->sendText('hello');
    $message = $client->receive(1.0); // ?Message
    $client->sendBinary("\x00\x01binary");
    $client->ping('hb');
    $client->close(1000, 'done');
});

Loop::run();
```

## Сервер: WebSocketServer

- Конструктор: `new WebSocketServer(WebSocketOptions $options = new WebSocketOptions())`.
- `attach(HttpServer $http): self` — регистрирует `WebSocketServer` (реализует `Renesans\Http\UpgradeHandlerInterface`) через `HttpServer::onUpgrade('websocket', $this)`.
- `handleUpgrade(ServerRequestInterface $request, UpgradeContext $context): ResponseInterface` — middleware-aware handshake: возвращает `101` (с `Sec-WebSocket-Accept` и выбранным subprotocol) либо ответ отказа; после отправки `101` запускает обработчики `onConnection`.
- `onConnection(callable(WebSocketConnection): void $handler): self` — обработчики выполняются в корутине соединения последовательно; после завершения всех handler'ов соединение закрывается с кодом `1000` (`Normal`), если не закрыто ранее; необработанное исключение handler'а закрывает соединение с кодом `1011` (`InternalError`) и пробрасывается дальше.
- `onHandshake(callable(ServerRequestInterface): ?ResponseInterface $handler): self` — pre-upgrade hook аутентификации/валидации. Вызывается до ответа `101` уже после глобальных middleware HttpServer; возврат `ResponseInterface` (например `401`/`403`) отклоняет handshake этим ответом (добавляется `Connection: close`, если не задан), `null` — разрешает. Можно регистрировать несколько hooks.
- `getOptions()`.

Порядок обработки upgrade-handshake: глобальные PSR-15 middleware `HttpServer` (в порядке регистрации, первый — внешний; `SessionMiddleware`, `AuthMiddleware`, `CsrfMiddleware`, `RateLimitMiddleware`, security headers, request-id, tracing и т.п.; per-route/group middleware `Router` к handshake не применяются) → проверки handshake `WebSocketServer` → `onHandshake` hooks → ответ `101`/отказ → middleware post-processing → отправка ответа. Если middleware возвращает `Response` (например `401`/`403`/`429`), `101` не отправляется, `onHandshake`/`onConnection` не вызываются, соединение закрывается; ответ middleware проходит пост-обработку остальных middleware (включая security headers/request-id/tracing). Middleware может добавить заголовки/атрибуты запроса: изменённый запрос виден в `onHandshake`, а для успешного соединения — в `WebSocketConnection::getRequest()`. `CsrfMiddleware` не блокирует `GET`-handshake, `RateLimitMiddleware` учитывает попытку до `101`. Заголовки middleware (security headers, `Set-Cookie`, `X-Request-Id`, `traceparent`, `RateLimit-*`) присутствуют и на `101`, и на ответе-отказе. События жизненного цикла HTTP-запроса (`RequestReceived`/`RequestHandled`/`RequestFailed`) для upgrade-handshake не публикуются (см. README `renesans/http`); request scope охватывает handshake и время жизни WebSocket-соединения.

Проверки handshake: только `GET` (иначе `405`), HTTP >= 1.1 (`400`), заголовки `Upgrade: websocket` и `Connection: upgrade` (`400`), `Sec-WebSocket-Version: 13` (иначе `426` с `Sec-WebSocket-Version: 13`), корректный `Sec-WebSocket-Key` (`400`), Origin (`403`, см. ниже), затем pre-upgrade hooks, затем `101` с `Sec-WebSocket-Accept` и выбранным subprotocol (первый клиентский из списка `options->subprotocols`); если совпадений нет, заголовок `Sec-WebSocket-Protocol` не отправляется.

Защита от CSWSH: если в handshake есть `Origin`, он должен быть разрешён **до** ответа `101`. По умолчанию (`allowedOrigins: null`) разрешаются только same-origin запросы: scheme (`http`/`https`), host и порт Origin должны совпадать со схемой соединения и `Host`; `Origin` с `ws:`/`wss:` не нормализуются; запросы без `Origin` (не-браузерные клиенты) допускаются, а `Origin: null`, несколько Origin-заголовков и malformed Origin отклоняются `403`. Явный allowlist задаётся `allowedOrigins: ['https://app.example.com', ...]` (точное сравнение scheme/host/port, дефолтные порты нормализуются; пустой массив запрещает все Origin). Аутентификацию и проверку токенов выполняйте в `onHandshake`, чтобы не открывать upgrade для неавторизованных запросов.

## Клиент: WebSocketClient

- `WebSocketClient::connect(string $url, array $headers = [], ?WebSocketOptions $options = null, ?float $timeout = null): WebSocketConnection`.
- Поддерживаются схемы `ws://` (порт по умолчанию `80`) и `wss://` (порт по умолчанию `443`, TLS 1.2/1.3). Для `wss://` по умолчанию проверяются сертификат и имя хоста (`tlsVerifyPeer`, `tlsVerifyPeerName`); CA задаётся `tlsCaFile`, имя — `tlsPeerName`, самоподписанные/доверие без проверки — только явно `tlsAllowSelfSigned: true` (и при необходимости `tlsVerifyPeer: false`). Ошибки TLS-рукопожатия и таймаут — `HandshakeException`.
- Клиент не добавляет `Origin` автоматически; при необходимости передайте его в `$headers` (сервер проверит по allowlist/same-origin).
- `$headers` — `array<string, string|list<string>>`; пользовательские заголовки могут переопределить стандартные. Имена/значения проверяются на допустимость (без CR/LF/control-символов и ведущих/завершающих пробелов), path/query URL — без пробелов/control/`#`.
- Если заголовок `Sec-WebSocket-Protocol` не задан вручную, отправляется из `$options->subprotocols`; серверный выбор проверяется на принадлежность предложенным.
- Ответ должен быть строго HTTP/1.1 со статусом `101`, корректными `Upgrade`, `Connection` и `Sec-WebSocket-Accept`; непредложенные `Sec-WebSocket-Extensions` и ответ с заголовками больше 65536 байт отклоняются `HandshakeException`.
- Вызывать только внутри корутины (иначе `LogicException`); таймаут — конечное неотрицательное число секунд (`0.0`/`null` — без таймаута).

## WebSocketConnection и Message

[`WebSocketConnection`](src/WebSocketConnection.php) (создаётся сервером/клиентом):

- `receive(?float $timeout = null): ?Message` — возвращает следующее текстовое/бинарное сообщение (собирает фрагменты, автоматически отвечает `Pong` на `Ping` при `autoPong: true`, обрабатывает `Close`); при закрытии/EOF возвращает `null`; по таймауту — `TimeoutException`; нарушение протокола — `ProtocolException` (с отправкой close-кадра).
- `send(Message $message)`, `sendText(string $text)`, `sendBinary(string $data)` — текстовый payload должен быть валидным UTF-8, иначе `InvalidArgumentException`; при закрытом соединении — `ConnectionClosedException`; сообщения больше `maxMessageBytes` отклоняются `MessageTooBigException`; исходящие сообщения больше `maxFrameBytes` автоматически фрагментируются (`Text`/`Binary` + `Continuation`, корректные `fin`).
- `ping(string $payload = '')`, `pong(string $payload = '')` — payload до 125 байт.
- `close(int $code = 1000, string $reason = '')` — код проверяется через `CloseCode::assertValid()`, reason <= 123 байт и валидный UTF-8; идемпотентно.
- `isClosed()`, `getSubprotocol()`, `getRequest()` (только у сервера), `getRemoteAddress()`.

[`Message`](src/Message.php) — `opcode` (`Opcode::Text|Binary`), `payload`; фабрики `Message::text()`, `Message::binary()`, методы `isText()`, `isBinary()`.

[`Opcode`](src/Opcode.php) — `Continuation`, `Text`, `Binary`, `Close`, `Ping`, `Pong`; `isControl()`, `isData()`.
[`CloseCode`](src/CloseCode.php) — enum стандартных кодов (`Normal=1000`, `GoingAway=1001`, `ProtocolError=1002`, `InvalidPayload=1007`, `PolicyViolation=1008`, `MessageTooBig=1009`, `InternalError=1011`, ...), `isValid(int)` (1000–1003, 1007–1014, 3000–4999), `assertValid(int)`.

## Настройки и лимиты

[`WebSocketOptions`](src/WebSocketOptions.php): `maxFrameBytes` (`1_048_576`), `maxMessageBytes` (`16_777_216`), `subprotocols` (`[]`, уникальные непустые HTTP-токены), `autoPong` (`true`), `allowedOrigins` (`null` — same-origin scheme+host+port; список origin — явный allowlist `http`/`https`), TLS-опции `tlsVerifyPeer` (`true`), `tlsVerifyPeerName` (`true`), `tlsCaFile` (`null`), `tlsPeerName` (`null`), `tlsAllowSelfSigned` (`false`), `writeTimeout` (`1.0` сек; `null` — без таймаута). Значения лимитов должны быть >= 1, элементы `subprotocols`/`allowedOrigins` — строками. При превышении лимита сообщения соединение закрывается кодом `1009` (`MessageTooBigException`), при прочих нарушениях протокола — `1002`/`1007`; ошибка/таймаут записи помечает соединение закрытым. Парсер и соединение используют очередь кадров по индексу, блочное маскирование и инкрементальную проверку UTF-8 (включая многобайтовые символы, разбитые между фрагментами).

## Исключения

`WebSocketException` (базовое), `ConnectionClosedException`, `HandshakeException`, `ProtocolException` (`getCloseCode()`), `MessageTooBigException` (код `1009`), `TimeoutException`.

## Сервис-провайдер (Application)

[`WebSocketServiceProvider`](../application-bindings/src/WebSocket/WebSocketServiceProvider.php) настраивает `WebSocketOptions`,
сервер и фабрику клиента из секции `websocket`; существующий статический API
`WebSocketClient::connect()` не меняется:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\WebSocket\WebSocketClientFactory;
use Renesans\WebSocket\WebSocketOptions;
use Renesans\WebSocket\WebSocketServer;
use Renesans\Bindings\WebSocket\WebSocketServiceProvider;

$app = new Application(__DIR__, new Config([
    'websocket' => [
        'options' => [
            'max_frame_bytes' => 1_048_576,
            'max_message_bytes' => 16_777_216,
            'subprotocols' => ['chat', 'v2'],
            'auto_pong' => true,
            'allowed_origins' => null, // null — same-origin; список — явный allowlist
            'tls' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'ca_file' => null,
                'peer_name' => null,
                'allow_self_signed' => false,
            ],
        ],
        'timeout' => 2.0, // таймаут по умолчанию для WebSocketClientFactory::connect()
    ],
]), new Env());

$app->register(new WebSocketServiceProvider());
$app->boot();

$options = $app->get(WebSocketOptions::class);
$server = $app->get(WebSocketServer::class);
$factory = $app->get(WebSocketClientFactory::class);
$server->onConnection(static function (Renesans\WebSocket\WebSocketConnection $connection): void {
    // ...
});

// внутри корутины:
// $connection = $factory->connect('ws://127.0.0.1:8080/echo');
```

Секция `options` необязательна — те же ключи можно указывать плоско в `websocket` (`max_frame_bytes`,
`max_message_bytes`, `subprotocols`, `auto_pong`, `allowed_origins`; поддерживаются camelCase-алиасы
`maxFrameBytes`, `maxMessageBytes`, `autoPong`, `allowedOrigins`). TLS-опции можно задать как
`tls.verify_peer` или плоско `tls_verify_peer` (аналогично `verify_peer_name`/`tls_verify_peer_name`,
`ca_file`/`tls_ca_file`, `peer_name`/`tls_peer_name`, `allow_self_signed`/`tls_allow_self_signed`).

Провайдер регистрирует singleton-сервисы `WebSocketOptions`, `WebSocketServer` и
`WebSocketClientFactory`. Фабрика предоставляет `connect($url, $headers = [], ?$options = null,
?$timeout = null)`, `getOptions()` и `getTimeout()`. Предварительно зарегистрированные в контейнере
сервисы не перезаписываются. Без секции `websocket` используются значения по умолчанию
`WebSocketOptions`. Некорректная конфигурация даёт
`Renesans\WebSocket\Exception\WebSocketException`. Для самостоятельного подключения пакету нужна
зависимость `renesans/application`.

## Комнаты, presence и broadcast (`WebSocketHub` / `RoomManager`)

Пакет предоставляет надстройку над `WebSocketConnection` без изменения существующего API сервера/клиента:

- `Hub\RoomManager` — комнаты (`join`/`leave`/`leaveAll`), лимиты, authorizer, хуки `enter`/`leave`/`update`, presence через `PresenceStoreInterface` и broadcast сырого текста с изоляцией ошибок доставки.
- `Hub\WebSocketHub` — фасад с JSON-сообщениями (`{"event":"...","data":...}`), presence-событиями, жизненным циклом `attach`/`serve` и опциональным pub/sub мостом для мульти-воркерного broadcast.
- `Hub\HubMessage` — кодирование/декодирование JSON-конверта (`event` + `data`, `data` может быть любым JSON-значением, включая `null`; пустые JSON-объекты сохраняются как `stdClass` и round-trip `{}` не превращается в `[]`).
- `Hub\HubOptions` — лимиты и настройки (включая `allowAnonymous: false` по умолчанию); `Hub\InMemoryPresenceStore` — встроенный in-memory presence-store.
- `Broadcast\PubSubBroadcastBridgeInterface`, `Broadcast\InMemoryBroadcastBroker`, `Broadcast\InMemoryBroadcastBridge`, `Broadcast\RedisBroadcastBridge` — абстракция pub/sub без жёсткой зависимости на Redis.

### Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\WebSocket\Hub\HubMessage;
use Renesans\WebSocket\Hub\HubOptions;
use Renesans\WebSocket\Hub\WebSocketHub;
use Renesans\WebSocket\Message;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketServer;

$hub = WebSocketHub::create(
    new HubOptions(
        maxRoomsPerConnection: 32,
        maxRoomSize: 1000,
        maxRooms: 10_000,
        presenceEvents: true, // broadcast presence.join / presence.leave / presence.update
    ),
    authorizer: static function (WebSocketConnection $connection, string $room): bool {
        // throw / false — join отклоняется, состояние комнат не меняется
        return $room === 'lobby' || $connection->getRequest()?->getHeaderLine('Authorization') !== '';
    },
);

$hub->attach(
    $server, // WebSocketServer, уже привязанный к HttpServer
    onOpen: static function (WebSocketConnection $connection, WebSocketHub $hub): void {
        $hub->join($connection, 'lobby', ['name' => 'guest'], participantId: 'user-42');
    },
    onMessage: static function (WebSocketConnection $connection, Message $message, WebSocketHub $hub): void {
        if (!$message->isText()) {
            return;
        }

        $event = HubMessage::fromMessage($message);

        if ($event->event === 'chat.send') {
            // JSON: {"event":"chat.message","data":...}; возвращает число локальных доставок
            $hub->broadcast('lobby', 'chat.message', $event->data);
        } elseif ($event->event === 'join') {
            $hub->join($connection, (string) ($event->data['room'] ?? 'lobby'));
        }
    },
    onClose: static function (WebSocketConnection $connection, WebSocketHub $hub): void {
        // disconnection уже выполнен в serve(): leaveAll() + presence.leave
    },
);
```

`$hub->attach(...)` регистрирует обработчик `WebSocketServer::onConnection()`, который выполняет
`onOpen` → цикл `receive()` с вызовом `onMessage` → `disconnect()` и `onClose` в `finally`.
Если нужен свой цикл чтения, вызывайте `$hub->disconnect($connection)` (идемпотентно удаляет
соединение из всех комнат и presence) в своём `finally`; также можно использовать отдельные методы
`join()`, `leave()`, `leaveAll()`, `send()`, `sendRaw()`.

Отправка и broadcast:

```php
$hub->send($connection, 'welcome', ['id' => 1]);                  // bool: false при ошибке записи/закрытии
$hub->sendRaw($connection, 'plain text');                        // bool
$hub->broadcast('lobby', 'chat.message', ['text' => 'hi']);      // int — доставлено локально
$hub->broadcastMany(['lobby', 'vip'], 'news', ['n' => 1]);       // дубли соединений убираются
$hub->broadcastAll('system.notice', ['down' => false]);          // всем открытым соединениям
$hub->broadcast('lobby', 'message', $data, except: $connection); // исключить одно соединение
$hub->broadcastRaw('lobby', 'raw payload');                      // сырой текст/JSON без обёртки
$hub->send($connection, 'bad', ['n' => NAN]);                    // InvalidArgumentException (не сериализуется)
```

- Broadcast рассылает только открытым соединениям; закрытые соединения вычищаются из комнат и
  presence. Ошибка записи одного соединения перехватывается, не прерывает доставку остальным и
  передаётся в `RoomManager::onDeliveryError(callable(WebSocketConnection, string, Throwable): void)`.
  Само соединение удаляется, если после ошибки оно закрыто (например, `ConnectionClosedException`);
  при прочих ошибках (например, временный таймаут записи) оно остаётся в комнате.
- Встроенной очереди исходящих сообщений/прикладного backpressure нет: запись идёт через
  `WebSocketConnection::sendText()` с мьютексом соединения и `writeTimeout`. В корутине broadcast
  доставляет сообщения соединениям конкурентно; медленный/залипший клиент ограничивается
  write-timeout, закрывается и не задерживает остальных получателей.
- Имена комнат: непустые, без control-символов, до `maxRoomNameBytes` (по умолчанию 128 байт).
  Невалидные имена/участник/metadata/UTF-8 payload дают `InvalidArgumentException`.
- `join()` по умолчанию fail-closed: без `authorizer` вход в комнату отклоняется (`false`). Для намеренного публичного доступа задайте `HubOptions(allowAnonymous: true)` или передайте `authorizer`. Отказ authorizer (включая исключение внутри callback) также означает fail closed.
  превышении `maxRoomsPerConnection` / `maxRoomSize` / `maxRooms`, дублирующемся `participantId` в
  комнате или закрытом соединении. Повторный `join()` того же соединения в ту же комнату идемпотентен
  (обновляет metadata, не создаёт дубль и не вызывает `enter` повторно).
- Хуки `RoomManager::onEnter()`, `onLeave()`, `onPresenceUpdate()` получают
  `(WebSocketConnection, string $room, string $participantId, array $metadata)`; исключения хуков
  изолируются и не ломают состояние менеджера.

### Presence

`RoomManager` хранит участников через `PresenceStoreInterface`:

```php
interface PresenceStoreInterface
{
    public function join(string $room, string $participantId, array $metadata = []): void;
    public function update(string $room, string $participantId, array $metadata): void;
    public function leave(string $room, string $participantId): void;

    /** @return array<string, array<string, mixed>> participantId => metadata */
    public function snapshot(string $room): array;
}
```

- По умолчанию используется `InMemoryPresenceStore`: хранит `participantId => metadata`, дубликаты
  схлопываются, `snapshot()` возвращает копию среза, пустые комнаты удаляются.
- `WebSocketHub::presence($room)` возвращает snapshot; `members($room)` — открытые соединения;
  `updatePresence($connection, $room, $metadata)` обновляет metadata и вызывает `presence.update`.
- `participantId` по умолчанию генерируется из объекта соединения (`c...`); можно задать явно
  (`join(..., participantId: 'user-42')`). Идентификатор фиксируется за соединением и должен быть
  уникальным в комнате.
- `metadata` — `array<string, mixed>`, обязаны быть JSON-сериализуемыми и укладываться в
  `maxMetadataBytes` (по умолчанию 8192 байта). Для мульти-воркеров можно передать свой store
  (например, Redis-backed) — пакет не требует Redis для работы presence; при shared store помните,
  что `participantId` должен быть глобально уникальным в комнате, а лимит `maxRoomSize` проверяется
  по локальным членам воркера.
- При `HubOptions(presenceEvents: true)` hub рассылает в комнату JSON-события
  `presence.join`, `presence.leave`, `presence.update` с `data = ['room' => ..., 'id' => ..., 'metadata' => [...]]`.
  По умолчанию события выключены.

### Мульти-воркерный broadcast (опционально)

`PubSubBroadcastBridgeInterface`:

```php
interface PubSubBroadcastBridgeInterface
{
    public function publish(string $channel, string $message): void;
    public function subscribe(string $channel, callable $onMessage): void;
}
```

In-memory loopback для тестов и локальной разработки: два `InMemoryBroadcastBridge` на общем
`InMemoryBroadcastBroker` (либо один bridge) обмениваются сообщениями синхронно; `close()` снимает
подписки.

```php
use Renesans\WebSocket\Broadcast\InMemoryBroadcastBridge;
use Renesans\WebSocket\Broadcast\InMemoryBroadcastBroker;
use Renesans\WebSocket\Hub\HubOptions;
use Renesans\WebSocket\Hub\RoomManager;
use Renesans\WebSocket\Hub\WebSocketHub;

$broker = new InMemoryBroadcastBroker();
$hubA = WebSocketHub::create(
    new HubOptions(broadcastChannel: 'my-app:ws', allowAnonymous: true), // authorizer или явный allowAnonymous
    bridge: new InMemoryBroadcastBridge($broker),
    nodeId: 'worker-a',
);
$hubB = WebSocketHub::create(
    new HubOptions(broadcastChannel: 'my-app:ws', allowAnonymous: true),
    bridge: new InMemoryBroadcastBridge($broker),
    nodeId: 'worker-b',
);
$hubA->listen(); // для in-memory регистрирует подписку и сразу возвращает управление
$hubB->listen();
```

При `broadcast*` hub сначала доставляет сообщение локальным соединениям, затем публикует конверт
`{"v":1,"origin":"<nodeId>","all":false,"rooms":[...],"payload":"<сообщение>"}` в `broadcastChannel`.
Полученные из pub/sub сообщения с `origin === nodeId` игнорируются (своя публикация не даёт дубля),
остальные доставляются локальным комнатам без повторной публикации; `broadcastMany` дедуплицирует
соединения между комнатами. Ошибки encode/publish/subscribe-сообщений сообщаются в
`WebSocketHub::onBridgeError(callable(Throwable, string, string): void)` и не ломают локальную рассылку;
`listen()` без bridge бросает `HubException`, а ошибка `subscribe()` — `HubException` и сбрасывает
`isListening()` в `false`. Если `subscribe()` блокирующий и штатно вернул управление (подписка
завершена), `isListening()` также становится `false`, и `listen()` можно вызвать повторно; для
in-memory bridge подписка отслеживается через `ActiveSubscriptionBridgeInterface`.

Redis-адаптер не тянет зависимость в пакет: `RedisBroadcastBridge` принимает две callable-функции
`publisher(string $channel, string $message): void` и
`subscriber(string $channel, callable(string, string): mixed): void`. Для подключения к
`Renesans\Redis\RedisClient` нужна опциональная зависимость `renesans/redis` (не входит в
`require` пакета):

```php
use Renesans\Redis\RedisClient;
use Renesans\WebSocket\Broadcast\RedisBroadcastBridge;

$bridge = new RedisBroadcastBridge(
    static fn (string $channel, string $message) => $redisClient->publish($channel, $message),
    static fn (string $channel, callable $onMessage) => $redisClient->subscribe(
        [$channel],
        static fn (string $channel, string $message): mixed => $onMessage($channel, $message),
    ),
);
```

Для Redis `listen()` блокирует корутину в `RedisClient::subscribe()` до отключения/остановки
подписки (callback может вернуть `false` только через свой мост); запускайте его в отдельной
корутине. В in-memory мосте `listen()` только регистрирует слушателя. Несколько вызовов `listen()`
на одном hub не создают повторную подписку (`isListening()`).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/websocket/tests
# или из корня
make test ARGS="--testsuite=WebSocket"
```
