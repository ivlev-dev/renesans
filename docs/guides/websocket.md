# WebSocket

Пакет: [`renesans/websocket`](../../packages/websocket/README.md). Реализован RFC 6455 поверх
`HttpServer` (`onUpgrade('websocket', ...)`) и корутин.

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

Клиент вызывается только внутри корутины; поддерживается `ws://` (TLS `wss://` пока не поддерживается).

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
- `WebSocketOptions`: `maxFrameBytes` (1 MiB), `maxMessageBytes` (16 MiB), `subprotocols`, `autoPong`;
- превышение лимита сообщения — закрытие кодом `1009`, ошибки протокола — `1002`/`1007`;
- исключения: `ConnectionClosedException`, `HandshakeException`, `ProtocolException`,
  `MessageTooBigException`, `TimeoutException`.

См. также [`packages/websocket/README.md`](../../packages/websocket/README.md).
