# renesans/websocket

WebSocket-сервер и клиент по RFC 6455 поверх `renesans/http` и `renesans/server`: рукопожатие, фрагментация, ping/pong, close-коды, subprotocols, лимиты.

Пространство имён: `Renesans\WebSocket`.

## Установка

```bash
composer require renesans/websocket
```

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

Клиент (должен вызываться внутри корутины; TLS `wss://` пока не поддерживается):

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
- `attach(HttpServer $http): self` — регистрирует обработчик upgrade через `HttpServer::onUpgrade('websocket', ...)`.
- `onConnection(callable(WebSocketConnection): void $handler): self` — обработчики выполняются в корутине соединения последовательно; после завершения всех handler'ов соединение закрывается с кодом `1000` (`Normal`), если не закрыто ранее.
- `getOptions()`.

Проверки handshake: только `GET` (иначе `405`), HTTP >= 1.1 (`400`), заголовки `Upgrade: websocket` и `Connection: upgrade` (`400`), `Sec-WebSocket-Version: 13` (иначе `426` с `Sec-WebSocket-Version: 13`), корректный `Sec-WebSocket-Key` (`400`). При успехе отвечает `101` с `Sec-WebSocket-Accept` и выбранным subprotocol (первый клиентский из списка `options->subprotocols`); если совпадений нет, заголовок `Sec-WebSocket-Protocol` не отправляется.

## Клиент: WebSocketClient

- `WebSocketClient::connect(string $url, array $headers = [], ?WebSocketOptions $options = null, ?float $timeout = null): WebSocketConnection`.
- Поддерживается схема `ws://` (порт по умолчанию `80`), `wss://` бросает `HandshakeException`.
- `$headers` — `array<string, string|list<string>>`; пользовательские заголовки могут переопределить стандартные. Имена/значения проверяются на допустимость (без CR/LF).
- Если заголовок `Sec-WebSocket-Protocol` не задан вручную, отправляется из `$options->subprotocols`; серверный выбор проверяется на принадлежность предложенным.
- Ответ должен быть HTTP/1.1 со статусом `101`, корректными `Upgrade`, `Connection` и `Sec-WebSocket-Accept`; иначе — `HandshakeException`.
- Вызывать только внутри корутины (иначе `LogicException`); таймаут — конечное неотрицательное число секунд (`0.0`/`null` — без таймаута).

## WebSocketConnection и Message

[`WebSocketConnection`](src/WebSocketConnection.php) (создаётся сервером/клиентом):

- `receive(?float $timeout = null): ?Message` — возвращает следующее текстовое/бинарное сообщение (собирает фрагменты, автоматически отвечает `Pong` на `Ping` при `autoPong: true`, обрабатывает `Close`); при закрытии/EOF возвращает `null`; по таймауту — `TimeoutException`; нарушение протокола — `ProtocolException` (с отправкой close-кадра).
- `send(Message $message)`, `sendText(string $text)`, `sendBinary(string $data)` — текстовый payload должен быть валидным UTF-8, иначе `InvalidArgumentException`; при закрытом соединении — `ConnectionClosedException`.
- `ping(string $payload = '')`, `pong(string $payload = '')` — payload до 125 байт.
- `close(int $code = 1000, string $reason = '')` — код проверяется через `CloseCode::assertValid()`, reason <= 123 байт и валидный UTF-8; идемпотентно.
- `isClosed()`, `getSubprotocol()`, `getRequest()` (только у сервера), `getRemoteAddress()`.

[`Message`](src/Message.php) — `opcode` (`Opcode::Text|Binary`), `payload`; фабрики `Message::text()`, `Message::binary()`, методы `isText()`, `isBinary()`.

[`Opcode`](src/Opcode.php) — `Continuation`, `Text`, `Binary`, `Close`, `Ping`, `Pong`; `isControl()`, `isData()`.
[`CloseCode`](src/CloseCode.php) — enum стандартных кодов (`Normal=1000`, `GoingAway=1001`, `ProtocolError=1002`, `InvalidPayload=1007`, `PolicyViolation=1008`, `MessageTooBig=1009`, `InternalError=1011`, ...), `isValid(int)` (1000–1003, 1007–1014, 3000–4999), `assertValid(int)`.

## Настройки и лимиты

[`WebSocketOptions`](src/WebSocketOptions.php): `maxFrameBytes` (`1_048_576`), `maxMessageBytes` (`16_777_216`), `subprotocols` (`[]`, уникальные непустые HTTP-токены), `autoPong` (`true`). Значения должны быть >= 1. При превышении лимита сообщения соединение закрывается кодом `1009` (`MessageTooBigException`), при прочих нарушениях протокола — `1002`/`1007`.

## Исключения

`WebSocketException` (базовое), `ConnectionClosedException`, `HandshakeException`, `ProtocolException` (`getCloseCode()`), `MessageTooBigException` (код `1009`), `TimeoutException`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/websocket/tests
# или из корня
make test ARGS="--testsuite=WebSocket"
```
