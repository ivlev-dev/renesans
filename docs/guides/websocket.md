# WebSocket

Пакет: [`renesans/websocket`](https://github.com/ivlev-dev/renesans/blob/main/packages/websocket/README.md). Реализован RFC 6455 поверх
`HttpServer` из [`renesans/http-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-server/README.md) (метапакет
[`renesans/http`](https://github.com/ivlev-dev/renesans/blob/main/packages/http/README.md); `onUpgrade('websocket', ...)`) и корутин.

## Сервер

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

$ws->attach($http);

$ws->onConnection(static function (WebSocketConnection $connection): void {
    $request = $connection->getRequest();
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

`attach()` регистрирует upgrade-обработчик; рукопожатие проверяет `GET`, `Upgrade: websocket`,
`Sec-WebSocket-Version: 13`, `Sec-WebSocket-Key`, выбирает subprotocol и отвечает `101`.
Каждый handler выполняется в корутине соединения; после его завершения соединение закрывается с
кодом `1000`.

## Клиент

Клиент вызывается только внутри корутины; поддерживаются `ws://` и `wss://` (TLS 1.2+/1.3,
проверка сертификата/имени включена по умолчанию; `tlsAllowSelfSigned` — только явно).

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
    $message = $client->receive(1.0);
    $client->sendBinary("\x00\x01binary");
    $client->ping('hb');
    $client->close(1000, 'done');
});

Loop::run();
```

## Возможности и ограничения

- фрагментация сообщений, автоматические `Pong` на `Ping` (`autoPong`), close-коды через `CloseCode`;
- `WebSocketOptions`: `maxFrameBytes` (1 MiB), `maxMessageBytes` (16 MiB), `subprotocols`, `autoPong`,
  `writeTimeout` (`1.0` сек по умолчанию; `null` отключает таймаут записи), `allowedOrigins`
  (`null` — same-origin scheme+host+port);
- превышение лимита сообщения — закрытие кодом `1009`, ошибки/таймаут записи закрывают соединение
  (`writeTimeout`), ошибки протокола — `1002`/`1007`;
- исключения: `ConnectionClosedException`, `HandshakeException`, `ProtocolException`,
  `MessageTooBigException`, `TimeoutException`.

См. также [`packages/websocket/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/websocket/README.md).

## Безопасность, TLS и upgrade через middleware

- `WebSocketOptions`: `allowedOrigins` (по умолчанию `null` — same-origin с проверкой **схемы**
  (`http`/`https`), `Host` и порта; можно задать точный allowlist `http`/`https`-origin'ов).
  `WebSocketServer` проверяет `Origin` **до** `101`: cross-origin, `null`, malformed, несовпадение
  схемы и несколько `Origin` отклоняются `403`. **BC/прокси:** за TLS-терминирующим прокси
  входящее соединение может быть plaintext `ws://`, а браузер присылает `Origin: https://...` —
  same-origin проверка не совпадёт по схеме; задайте явный `allowedOrigins` (или завершайте TLS на
  самом сервере). `onHandshake(callable(ServerRequestInterface): ?ResponseInterface)` позволяет
  вернуть `401`/`403` и отклонить handshake до `101`.
- Handshake проходит через глобальные PSR-15 middleware `HttpServer::use()`: `AuthMiddleware`,
  `SessionMiddleware`, `RateLimitMiddleware` (лимит расходуется до `101`), security headers,
  request-id, tracing. Отказ middleware — ответ `401/403/429`, `101` не отправляется. Per-route
  middleware роутера к handshake не применяются. `WebSocketServer` использует
  `UpgradeHandlerInterface`; см. [`http-api.md`](http-api.md).
- `WebSocketClient` поддерживает `ws://` и `wss://` (443 по умолчанию), TLS 1.2+/1.3,
  `verify_peer`/`verify_peer_name` включены по умолчанию; самоподписанные — только явной опцией.
- Производительность: очередь кадров по индексу (без `array_shift`), блочное маскирование
  payload, инкрементальная UTF-8-валидация фрагментированных сообщений.

## Hub: комнаты, presence, broadcast

Пространство имён `Renesans\WebSocket\Hub` / `Broadcast`:

```php
use Renesans\WebSocket\Hub\HubOptions;
use Renesans\WebSocket\Hub\InMemoryPresenceStore;
use Renesans\WebSocket\Hub\WebSocketHub;

$hub = new WebSocketHub(
    options: new HubOptions(
        maxRoomsPerConnection: 16,
        maxRoomSize: 1000,
        maxRooms: 10000,
        maxRoomNameBytes: 128,
        presenceEvents: true,
    ),
    presence: new InMemoryPresenceStore(),
    authorizer: static fn ($connection, string $room): bool => $room !== 'admin' || $user->isAdmin(),
);

$hub->join($connection, 'orders.42', ['role' => 'customer']);
$hub->broadcast('orders.42', 'order.updated', ['id' => 42]); // JSON {"event":"order.updated","data":{...}}
$hub->broadcastMany(['orders.42', 'admin'], 'notice', ['text' => '...']);
$hub->leave($connection, 'orders.42');
$hub->disconnect($connection); // очистка комнат/presence
```

- `RoomManager`/`WebSocketHub`: `join/leave/leaveAll/disconnect/isMember/roomsOf/members`,
  broadcast в одну/несколько комнат/всем, `except`, `sendRaw`/`broadcastRaw*`, JSON-конверт
  `HubMessage` (`toJson`/`fromJson`/`fromMessage`). Только открытым соединениям; ошибки записи
  изолируются (`onDeliveryError`), закрытые соединения удаляются.
- Авторизация `authorizer` fail-closed при исключении/`false`; `HubOptions(allowAnonymous: false)`
  по умолчанию, поэтому `join()` без `authorizer` отклоняется (`false`); для намеренно публичного
  доступа задайте `allowAnonymous: true` или передайте `authorizer`. Лимиты `HubOptions`; хуки
  `onEnter/onLeave/onPresenceUpdate`.
- **Presence:** `PresenceStoreInterface` + `InMemoryPresenceStore` (snapshot, дедупликация по
  `participantId`, удаление пустых комнат, лимит размера metadata, optional события
  `presence.join/leave/update`). Для нескольких воркеров нужен shared store (Redis/БД).
- **Мульти-воркерный broadcast:** `PubSubBroadcastBridgeInterface`, `InMemoryBroadcastBroker`/
  `InMemoryBroadcastBridge`, `RedisBroadcastBridge` (callable publisher/subscriber; конверт с
  `origin`/`nodeId` подавляет собственные сообщения и дубли; ошибки bridge изолируются и идут в
  `onBridgeError`). `listen()` идемпотентен; для `RedisClient::subscribe()` блокирующий вызов
  запускайте в отдельной корутине.
- **Ограничения:** исходящая запись синхронная через `WebSocketConnection::sendText()` с
  мьютексом (без отдельной очереди/timing-out); `maxRoomSize` считается по локальным членам
  воркера. Для однонаправленных событий сервер → клиент используйте [SSE](sse.md)
  (`Renesans\Http\Sse\SseEvent`/`SseResponse`) поверх `StreamingBody`.
