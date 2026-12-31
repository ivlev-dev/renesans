# renesans/server

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Корутиновый TCP/TLS-сервер, UDP-сокет и абстракция соединения для Renesans: неблокирующий accept и TLS handshake, ALPN, чтение с буфером, таймауты, лимиты и конкурентная запись.

Пространство имён: `Renesans\Server`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/server":"0.1.0"}}}'
composer require renesans/server:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Server\Connection;
use Renesans\Server\ServerOptions;
use Renesans\Server\TcpServer;
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

$loop = new EventLoop();
Loop::set($loop);

$server = new TcpServer(
    '127.0.0.1:0',
    new ServerOptions(
        maxConnections: 1000,
        readTimeout: 30.0,
        writeTimeout: 30.0,
        readChunkSize: 65536,
    ),
    $loop,
);

$server->onConnection(static function (Connection $connection): void {
    $line = $connection->readLine(1024);

    if ($line !== null) {
        $connection->write('echo: ' . $line);
    }
});

$server->start();
echo $server->getAddress(); // например 127.0.0.1:43210

// Обработчик выполняется в отдельной корутине; соединение автоматически закрывается после выхода из handler
async(static function () use ($server): void {
    delay(1.0);
    $server->stop(1.0);
});

$loop->run();
Loop::reset();
```

## Классы и API

### UdpSocket

[`UdpSocket`](src/UdpSocket.php) — неблокирующий UDP-сокет с интеграцией в `EventLoop`:
`start()` биндит `udp://host:port`, `onDatagram(callable(UdpDatagram): void)` получает
датаграммы (`data`, `peer`, `local`), `sendTo(string $data, string $peer): int` отправляет
ответ, `stop()` снимает watcher и закрывает сокет; деструктор автоматически останавливает сокет. Конструктор `new UdpSocket(string $address = '127.0.0.1:0', ?EventLoop $loop = null, bool $reusePort = false)` поддерживает `SO_REUSEPORT`; исключение одного handler'а перенаправляется в error handler цикла и не обрывает обработку остальных датаграмм. Адрес — `127.0.0.1:0`, `udp://[::1]:9000`
и т.п.; нулевой порт выбирается ОС.

```php
$socket = new UdpSocket('udp://127.0.0.1:0', $loop);
$socket->onDatagram(static function (UdpDatagram $datagram) use ($socket): void {
    $socket->sendTo('echo:' . $datagram->data, $datagram->peer);
});
$socket->start();
```

### TcpServer

[`TcpServer`](src/TcpServer.php):

```php
new TcpServer(string $address = '127.0.0.1:0', ?ServerOptions $options = null, ?EventLoop $loop = null)
```

- Адрес: `host:port` или `tcp://host:port`, включая IPv6 `[::1]:0`; порт `0` — эфемерный. Схемы кроме `tcp` и адреса без порта отклоняются `InvalidArgumentException`.
- `onConnection(callable(Connection): void $handler): self` — можно зарегистрировать несколько обработчиков; они вызываются последовательно, пока соединение не закрыто.
- `reloadTlsCertificates(?TlsOptions $tls = null): void` / `reload()` — перечитывает сертификат/ключ/passphrase и обновляет SSL-контекст listen-сокета без рестарта; существующие соединения не рвутся, новые handshake используют новый сертификат. `getTlsOptions(): ?TlsOptions`, `getLoop(): EventLoop`.
- `setAcceptErrorHandler(callable(\Throwable): void)` — обработчик ошибок accept (по умолчанию пишется в `error_log`; исключение обработчика логируется и не срывает снятие watcher/backoff); `getAcceptFailureCount()`, `getConsecutiveAcceptFailures()`, `getAcceptBackoffCount()` — метрики ошибок accept. `EAGAIN`/`EWOULDBLOCK` считаются нормальным завершением accept-цикла без логирования и backoff; `EMFILE`/`ENFILE` и прочие ошибки включают экспоненциальный backoff watcher'а без spin-цикла.
- `start(): void` — биндит сокет (non-blocking, `SO_REUSEADDR`, `TCP_NODELAY`, опционально `SO_REUSEPORT`), запускает accept-watcher; повторный вызов бросает `ServerAlreadyRunningException`, ошибка bind — `ServerException`. При заданном `ServerOptions::$tls` проверяет читаемость сертификата и ключа (`ServerException`), а для каждого принятого соединения выполняет неблокирующий TLS handshake; handler вызывается только после успешного завершения handshake.
- `serve(): void` — `start()` при необходимости и запуск `EventLoop::run()`.
- `stop(?float $timeout = null): void` — прекращает приём новых соединений и ждёт завершения активных handler'ов. Вне корутины: без таймаута или `timeout === 0.0` соединения закрываются сразу, при заданном таймауте принудительное закрытие планируется таймером. В корутине: `null` — ждать завершения, `0.0` — закрыть сразу, число — ждать с таймаутом и затем закрыть принудительно.
- `getAddress()`, `getHost()`, `getPort()` — доступны только после `start()` (иначе `LogicException`); `isRunning()`, `getConnectionCount()`.
- Деструктор останавливает сервер и закрывает соединения.

### ServerOptions

[`ServerOptions`](src/ServerOptions.php): `backlog` (`511`), `maxConnections` (`10000`), `readTimeout` (`15.0`), `writeTimeout` (`30.0`), `readChunkSize` (`65536`), `reusePort` (`false`), `tls` (`null`), `idleTimeout` (`60.0`), `allowInfiniteTimeouts` (`false`). `idleTimeout` используется как fallback для read/write-таймаутов, если `readTimeout`/`writeTimeout` равны `0.0` (при положительном основном таймауте он не уменьшается). `maxTotalReadBufferBytes` (`67108864`) — глобальный лимит суммарных буферов чтения всех соединений (`0` отключает). Таймауты — секунды (`float`): `0.0` означает отсутствие таймаута, отрицательные/неконечные значения отклоняются. Если и `readTimeout`/`writeTimeout`, и `idleTimeout` равны `0.0`, конструктор требует явный `allowInfiniteTimeouts: true`, иначе бросает `InvalidArgumentException`. При достижении `maxConnections` новые соединения принимаются и сразу закрываются; соединения с незавершённым TLS handshake также учитываются в лимите. `tls` — экземпляр [`TlsOptions`](src/TlsOptions.php) для работы поверх TLS, `null` — plain TCP.

### TlsOptions

[`TlsOptions`](src/TlsOptions.php) — неизменяемая конфигурация серверного TLS:

```text
new TlsOptions(
    string $localCert,
    ?string $localKey = null,
    ?string $passphrase = null,
    array $alpnProtocols = [],
    bool $verifyPeer = false,
    ?string $ciphers = null,
    float $handshakeTimeout = 5.0,
    bool $allowSelfSigned = false,
    bool $verifyPeerName = true,
    string $minimumTlsVersion = '1.2',
)
```

- `localCert` — путь к PEM-сертификату (обязателен); `localKey` — путь к закрытому ключу, по умолчанию используется `localCert`; `passphrase` — пароль ключа; `ciphers` — список шифров OpenSSL.
- `alpnProtocols` — `list<string>` предпочитаемых ALPN-протоколов в порядке серверного предпочтения, например `['h2', 'http/1.1']`; пустой список отключает ALPN.
- `verifyPeer` — значение `verify_peer` для серверного SSL-контекста (по умолчанию `false`).
- `handshakeTimeout` — таймаут неблокирующего TLS handshake в секундах (`5.0` по умолчанию, `0.0` — без таймаута); отрицательные и неконечные значения отклоняются.
- Строковые параметры (`localCert`, `localKey`, `passphrase`, `ciphers`) обрезаются по краям и не могут быть пустыми; ALPN-протоколы не могут быть пустыми, содержать запятую, недопустимые символы или дублироваться. Нарушения — `InvalidArgumentException`.
- Нечитаемый, повреждённый сертификат/ключ, неверный passphrase или несоответствие пары сертификат-ключ обнаруживаются при `start()`/`reloadTlsCertificates()` — `ServerException`, при неуспешном reload старый рабочий контекст остаётся активным. Неуспешный или просроченный handshake молча закрывает сокет, handler не вызывается; handshake ждёт и читаемости, и записываемости; `stop()` прерывает незавершённые handshake.

Пример TLS-сервера с ALPN:

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Server\Connection;
use Renesans\Server\ServerOptions;
use Renesans\Server\TcpServer;
use Renesans\Server\TlsOptions;

$loop = new EventLoop();
Loop::set($loop);

$server = new TcpServer(
    '127.0.0.1:8443',
    new ServerOptions(
        tls: new TlsOptions(
            localCert: __DIR__ . '/cert.pem',
            localKey: __DIR__ . '/key.pem',
            alpnProtocols: ['h2', 'http/1.1'],
            handshakeTimeout: 5.0,
        ),
    ),
    $loop,
);

$server->onConnection(static function (Connection $connection): void {
    $connection->write(sprintf(
        "tls=%s protocol=%s alpn=%s cipher=%s\n",
        $connection->isTls() ? 'yes' : 'no',
        $connection->getTlsProtocol() ?? '-',
        $connection->getTlsAlpnProtocol() ?? '-',
        $connection->getTlsCipher() ?? '-',
    ));
});

$server->start();
```

### Connection

[`Connection`](src/Connection.php) (создаётся сервером, конструктор помечен `@internal`):

- `read(int $maxLength = 0, ?float $timeout = null): string` — возвращает до `$maxLength` байт (по умолчанию `readChunkSize`), ждёт данные при необходимости; при EOF возвращает `''`. `maxLength < 0` — `InvalidArgumentException`.
- `readExactly(int $length, ?float $timeout = null): string` — читает ровно `$length` байт; при закрытии раньше времени или EOF — `ConnectionClosedException`; `$length === 0` -> `''`.
- `readLine(int $maxLength = 8192, ?float $timeout = null): ?string` — строка вместе с `\n`; при EOF без данных возвращает `null`; превышение лимита — `LimitExceededException`.
- `write(string $data, ?float $timeout = null): void` — пишет все данные (чанками), сериализует конкурентные записи мьютексом; при закрытии/ошибке — `ConnectionClosedException`.
- `close(): void` — идемпотентно закрывает сокет, отменяет watcher/таймеры, будит ожидающего читателя исключением.
- `getId()`, `getRemoteAddress()`, `getLocalAddress()`, `getOptions()`, `getStream()`, `isClosed()`, `isReadEof()`.
- `isTls(): bool` — было ли соединение установлено поверх TLS; `getTlsProtocol(): ?string` (например `TLSv1.3`), `getTlsAlpnProtocol(): ?string` (выбранный ALPN-протокол, например `h2`, или `null`), `getTlsCipher(): ?string` — метаданные handshake, для plain TCP и при отсутствии ALPN возвращают `null`/`false`.

Таймаут чтения/записи в методах: `null` — использовать `readTimeout`/`writeTimeout` из опций; `0.0` — без таймаута; положительное число — сек.

## Особенности и ограничения

- Все методы чтения/записи должны вызываться внутри корутины; чтение без данных приостанавливает текущую корутину до появления данных/таймаута/закрытия.
- Поддерживается только один одновременный читатель на соединение: параллельный `read*` бросает `LogicException`.
- Read-watcher включается только при активном ожидании чтения; данные не буферизуются у простаивающих соединений. Превышение лимита буфера соединения (`max(1 048 576, readChunkSize * 4)`) или глобального бюджета (`maxTotalReadBufferBytes`) закрывает соединение с `LimitExceededException`. Параллельные `read*`, включая buffered fast-path, бросают `LogicException`; буфер читается по offset без квадратичного копирования остатка.
- Если handler бросает исключение, оно перебрасывается в event loop через `queue()`, а соединение всё равно закрывается и удаляется из учёта.
- TLS завершается на `TcpServer` через OpenSSL (`stream_socket_enable_crypto`, неблокирующе): handshake не блокирует event loop, а для каждого соединения вызывается один watcher; поддержан один сертификат на сервер (без SNI-выбора сертификатов), ALPN выбирается OpenSSL из `TlsOptions::$alpnProtocols`. Требуется расширение `openssl`.
- Потокобезопасность отсутствует — сервер однопроцессный, расчёт на один event loop.

## Исключения

`ServerException` (базовое), `ConnectionClosedException`, `LimitExceededException`, `TimeoutException`, `ServerAlreadyRunningException`.

## Интеграция

`TcpServer` — транспортный слой для `renesans/http` (`HttpServer`), а `HttpServer` + `WebSocketServer` из `renesans/websocket` используют upgrade-механизм HTTP-сервера. Передав `ServerOptions(tls: new TlsOptions(...))` в `HttpServer`, можно получить HTTPS с выбором HTTP/2 или HTTP/1.1 по ALPN (см. [`renesans/http`](../http/README.md)).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/server/tests
# или из корня
make test ARGS="--testsuite=Server"
```
