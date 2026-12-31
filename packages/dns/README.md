# renesans/dns

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

DNS wire-кодек и корутиновый UDP/TCP-клиент поверх `renesans/event-loop` и `renesans/coroutine`: сообщения с EDNS0, основные типы записей, повторы, TCP-fallback для усечённых ответов, TTL-кеш positive/negative ответов, coalescing одновременных запросов и переиспользуемый UDP-сокет с демультиплексированием по DNS ID.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/dns":"0.1.0"}}}'
composer require renesans/dns:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Coroutine\Future;
use Renesans\Dns\DnsClient;
use Renesans\Dns\DnsClientOptions;
use Renesans\Dns\RecordType;
use Renesans\EventLoop\Loop;
use function Renesans\Coroutine\async;

$client = new DnsClient(
    '127.0.0.1:53',
    new DnsClientOptions(timeout: 2.0, retries: 1, tcpFallbackOnTruncated: true),
);

$future = async(static function () use ($client): array {
    $addresses = $client->resolve('example.com', RecordType::A);
    $response = $client->query('example.com', RecordType::MX);

    return [$addresses, $response->rcode, $response->answers];
});

Loop::run();
[$addresses, $rcode, $answers] = $future->await();
```

`query()`/`resolve()` выполняются только внутри корутины; вне её — `LogicException`.

## DnsClient

[`DnsClient`](src/DnsClient.php):

- Конструктор `new DnsClient(string $nameserver, ?DnsClientOptions $options = null, ?EventLoop $loop = null)`. `$nameserver` — IPv4, hostname, IPv6 в скобках `[::1]:5353` либо без скобок; можно указать порт через `host:port`, иначе берётся `options->port`. Невалидный адрес/порт — `InvalidArgumentException`. Hostname nameserver разрешается лениво в дочернем процессе без блокировки event loop (результат кешируется; hostname из недоверенной конфигурации — потенциальный SSRF-риск, ограничивайте destinations на уровне приложения).
- `query(string $name, RecordType|int $type = RecordType::A, ?int $id = null, ?int $deadline = null): Message` — отправляет запрос по UDP (ID генерируется случайно, если не передан) и возвращает раскодированный ответ. Ответы с чужим ID, не-ответы, несовпадающие opcode/вопрос/класс/тип или пришедшие не от nameserver игнорируются до таймаута; TCP-ответы проверяются теми же правилами. Кешируются и возвращаются копии `Message` (мутации вызывающего не портят кеш). необязательный `$deadline` (абсолютное время в наносекундах, как `hrtime(true)`) ограничивает суммарное ожидание попыток/coalesced-запроса. Ошибки DNS в ответе (NXDOMAIN, SERVFAIL и т.п.) **не** бросаются исключением — проверяйте `rcode`/`getRcode()`.
- `resolve(string $name, RecordType|int $type = RecordType::A): array` — выбирает из `answers` строковые значения записей A/AAAA.
- `getOptions(): DnsClientOptions`, `getNameserver(): string` (`host:port`).
- `clearCache(): void` — полностью очищает TTL-кеш; `getCacheSize(): int` — число живых записей (просроченные отбрасываются).
- `close(): void` — закрывает UDP-сокет, отменяет активные UDP/TCP обмены и ожидающие таймеры/вотчеры, отклоняет незавершённые запросы и запрещает запись в кеш для операций закрытого поколения; вызывается также из деструктора. После `close()` клиент можно использовать снова.
- Кеш: положительные ответы (`NOERROR` с записями) кешируются на минимальный TTL среди записей ответа (OPT игнорируется), отрицательные (`NXDOMAIN` и `NOERROR` без ответов) — на `min(TTL SOA, SOA.minimum)` из authority, а при отсутствии SOA — на `negativeCacheTtl`. TTL ограничивается сверху `cacheMaxTtl`; TTL `0` и транзиентные ошибки (`SERVFAIL`, `REFUSED`, ...) не кешируются. Размер кеша ограничен `cacheMaxEntries`, при переполнении вытесняются просроченные записи и запись с ближайшим истечением. Ключ — каноническое имя (без учёта регистра/завершающей точки) и тип.
- Coalescing: одновременные запросы с одинаковым именем и типом ожидают один сетевой обмен; каждому вызывающему возвращается копия ответа с его `id` (включая явно переданный). Кеш и in-flight запросы разделяются между корутинами одного экземпляра `DnsClient`.
- UDP-транспорт: один неблокирующий UDP-сокет на nameserver переиспользуется между запросами; ответы демультиплексируются по `id` и проверяются по вопросу/источнику через обработчик читаемости event-loop, который снимается, когда очередь ожидающих пуста. Повреждённые пакеты игнорируются до таймаута; TCP-этап повторяется при ошибках/невалидном ответе. При конфликте явно заданных одинаковых ID запрос уходит через отдельный временный сокет. Таймеры ожидания отменяются при ответе/таймауте/`close()`.
- Повторы: всего `retries + 1` попыток по UDP; после исчерпания — `TransportException` с предыдущим `TimeoutException`/`TransportException`.
- EDNS0: если `useEdns` и `udpPayloadSize > 512`, в additional добавляется OPT-запись с `class = udpPayloadSize`.
- Если пришёл ответ с `tc = true` и `tcpFallbackOnTruncated = true`, запрос повторяется по TCP (2-байтовый префикс длины). Таймаут TCP-этапа также превращается в `TransportException`.

[`DnsClientOptions`](src/DnsClientOptions.php) — `readonly`-объект:

| Поле | По умолчанию | Ограничения |
|------|--------------|-------------|
| `timeout` | `2.0` | Положительное конечное число (сек). |
| `retries` | `1` | ≥ 0. |
| `udpPayloadSize` | `1232` | 0…65535. |
| `useEdns` | `true` | — |
| `tcpFallbackOnTruncated` | `true` | — |
| `port` | `53` | 1…65535. |
| `cacheEnabled` | `true` | Включить TTL-кеш ответов. |
| `cacheMaxEntries` | `256` | ≥ 0; максимум записей кеша (0 отключает кеш). |
| `cacheMaxTtl` | `3600.0` | Положительное конечное число (сек); верхняя граница TTL кеша. |
| `negativeCacheTtl` | `30.0` | ≥ 0, конечное (сек); TTL отрицательного ответа без SOA; 0 отключает negative-кеш. |
| `coalesceInFlight` | `true` | Объединять одновременные запросы одного имени/типа в один обмен. |
| `randomizeCase` | `false` | 0x20-рандомизация регистра QNAME с точной проверкой ответа (опционально, меняет регистр в wire-запросе). |

## Модель сообщений и кодек

- [`Message`](src/Message.php): публичные поля `id`, `qr`, `opcode`, `aa`, `tc`, `rd`, `ra`, `rcode`, массивы `questions`, `answers`, `authorities`, `additionals`. Фабрики `Message::query(DnsName|string $name, RecordType|int $type = RecordType::A, bool $rd = true, ?int $id = null)` и `Message::responseTo(self $query, Rcode|int $rcode = Rcode::NOERROR, bool $aa = false, bool $tc = false, bool $ra = false)` (копирует id/opcode/rd/questions). Методы `isResponse()`, `getRcode()`.
- [`DnsName`](src/DnsName.php): валидация меток 1…63 байт и имени ≤ 255 wire-байт; `fromString()`, `getLabels()`, `getName()` (без завершающей точки), `toString()` (с точкой; корень — `'.'`), `isRoot()`, `equals()` (без учёта регистра), `toWire()`, `fromWire(string $data, int &$offset, int $maxJumps = 128)` с защитой от циклов/выхода за границы (`FormatException`).
- [`Question`](src/Question.php): `DnsName $name`, `int $type`, `int $class` (по умолчанию IN).
- [`ResourceRecord`](src/ResourceRecord.php): `DnsName $name`, `int $type`, `int $class`, `int $ttl`, `mixed $data`; `data` нормализуется по типу: A/AAAA — строки IP, NS/CNAME/PTR — `DnsName`, MX — [`MxRecord`](src/MxRecord.php), SRV — [`SrvRecord`](src/SrvRecord.php), SOA — [`SoaRecord`](src/SoaRecord.php), TXT — [`TxtRecord`](src/TxtRecord.php), CAA — [`CaaRecord`](src/CaaRecord.php), неизвестные типы — сырая строка. Принимаются как объекты, так и массивы с соответствующими полями.
- [`DnsCodec`](src/DnsCodec.php): `encode(Message $message): string`, `decode(string $data): Message` (сжатие имён, защита от циклов, лимиты; ошибки формата — `FormatException`), `isResponse(string $data): bool`.
- Перечисления: [`RecordType`](src/RecordType.php) (`A`, `NS`, `CNAME`, `SOA`, `PTR`, `MX`, `TXT`, `AAAA`, `SRV`, `OPT`, `CAA`, плюс произвольный `int`), [`RecordClass`](src/RecordClass.php) (`IN`, `CH`, `HS`, `ANY`), [`Rcode`](src/Rcode.php) (`NOERROR`, `FORMERR`, `SERVFAIL`, `NXDOMAIN`, `NOTIMP`, `REFUSED`, `YXDOMAIN`, `YXRRSET`, `NXRRSET`, `NOTAUTH`, `NOTZONE`, `BADVERS`; 4-битное поле в заголовке ограничивает `rcode` значением 0…15).

## Исключения

Базовый `DnsException` (`RuntimeException`), наследники: `FormatException` (некорректный пакет), `TransportException` (сетевые ошибки/таймауты после повторов), `DnsServerException`. Ошибки конфигурации/аргументов — стандартный `InvalidArgumentException`.

## Ограничения

- DNS-сервер в пакет не входит.
- AXFR/IXFR, DNSSEC-валидация и запись OPT в декодированные additional не реализованы как отдельные сервисы: кодек декодирует OPT как запись с сырыми данными.
- TTL записей в кешированном ответе не уменьшается; истечение определяется внутренним дедлайном, вычисленным из TTL ответа. Вытеснение кеша использует heap по времени истечения; `DnsCodec::encode()` отклоняет сообщения длиннее 65535 байт.
- Используются неблокирующие сокеты с ожиданием через event-loop: UDP-ответы приходят через `onReadable`, TCP-этап использует `awaitReadable()`/`awaitWritable()`.
- Переиспользуемый UDP-сокет и вотчер закрываются/снимаются в `close()`; после `close()` экземпляр можно использовать снова (сокет откроется лениво), кеш при этом очищается.

## Интеграция

Зависит от `renesans/coroutine` и `renesans/event-loop`; может использоваться для собственного резолвинга в приложении/HTTP-клиенте.

## Тесты

```bash
make test ARGS="--testsuite=Dns"
docker compose exec -T php ./vendor/bin/phpunit packages/dns/tests
```
