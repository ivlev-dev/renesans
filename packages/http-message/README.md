# renesans/http-message

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Реализация PSR-7 (`RequestInterface`, `ResponseInterface`, `ServerRequestInterface`, `StreamInterface`, `UriInterface`, `UploadedFileInterface`) и PSR-17 фабрик для HTTP-сообщений без внешних зависимостей.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/http-message":"0.1.0"}}}'
composer require renesans/http-message:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\UploadedFile;
use Renesans\Http\Message\Uri;

$request = new ServerRequest(
    'POST',
    'https://example.com/users?page=2',
    ['Content-Type' => 'application/json'],
    '{"name":"Alice"}',
);

$request = $request
    ->withQueryParams(['page' => 2, 'sort' => 'name'])
    ->withAttribute('route.user', 'alice')
    ->withUploadedFiles([
        'avatar' => new UploadedFile(new Stream('image-bytes'), 11, UPLOAD_ERR_OK, 'avatar.png', 'image/png'),
    ]);

$response = new Response(
    201,
    ['Content-Type' => 'application/json'],
    '{"id":1}',
);

$response = $response
    ->withAddedHeader('X-Request-Id', 'abc')
    ->withStatus(200)
    ->withBody(new Stream('{"ok":true}'));

var_dump($response instanceof ResponseInterface, (string) $request->getUri()->getAuthority());
```

## Классы

- [`Request`](src/Request.php) — `new Request(string $method, UriInterface|string $uri, array $headers = [], mixed $body = null, string $version = '1.1')`. Тело принимает `StreamInterface`, строку, ресурс потока или `null`. Реализует все методы PSR-7 `RequestInterface`; `Host` автоматически выводится из URI, если заголовок не задан явно (с учётом порта, кроме стандартного). `getRequestTarget()` возвращает путь с query (или `/`), переопределяется `withRequestTarget()`.
- [`ServerRequest`](src/ServerRequest.php) — наследник `Request`, реализует `ServerRequestInterface`; конструктор дополнительно принимает `array $serverParams = []`. `getQueryParams()` лениво парсит query из URI (`parse_str`) и кэширует; `withQueryParams()` задаёт явные параметры, которые сохраняются при последующем `withUri()`, пока query не был задан явно. `withUploadedFiles()` рекурсивно проверяет `UploadedFileInterface`, `withParsedBody()` принимает массив/объект/`null`. Атрибуты: `getAttribute()`, `withAttribute()`, `withoutAttribute()`, `getAttributes()`. `withAddedAttributes(array $attributes)` — вспомогательный метод для пакетной установки (помечен `@internal`).
- [`Response`](src/Response.php) — `new Response(int $status = 200, array $headers = [], mixed $body = null, string $version = '1.1', string $reason = '')`. Код 100…599, иначе `InvalidArgumentException`. Управляющие символы (`0x00`–`0x1F`, `0x7F`, включая CR/LF) в reason phrase запрещены как в конструкторе, так и в `withStatus()` — `InvalidArgumentException`. Фраза ответа по умолчанию берётся из [`ReasonPhrases`](src/ReasonPhrases.php) (`ReasonPhrases::get(int $code): string`, неизвестный код — пустая строка). `withStatus()` и остальные `with*` возвращают новый экземпляр; при совпадении значений может вернуться тот же объект.
- [`Uri`](src/Uri.php) — `new Uri(string $uri = '')`; разбор scheme/authority/userinfo/host/port/path/query/fragment, нормализация схемы/хоста к нижнему регистру, удаление стандартных портов (`http:80`, `https:443`, `ftp:21`, `ws:80`, `wss:443`) из `getPort()` и строкового представления, корректировка порта при смене схемы, IPv6-хосты в скобках. Неизменяемые `with*` методы. `Uri::fromTrustedHttpRequest()` — внутренний хелпер для сервера.
- [`Stream`](src/Stream.php) — `new Stream(mixed $stream = '')`: строка (внутренний изменяемый строковый буфер) или ресурс потока. Реализует `StreamInterface`: чтение, запись, `seek()`, `rewind()`, `getContents()`, `getMetadata()`, `detach()`, `close()`. После `detach()`/`close()` операции чтения/записи/позиционирования бросают `RuntimeException`. `__toString()` возвращает содержимое (для seekable-ресурса с `rewind`). У потоков/сокетов `getSize()` может быть `null`.
- [`UploadedFile`](src/UploadedFile.php) — `new UploadedFile(StreamInterface|string $file, int $size, int $error, ?string $clientFilename = null, ?string $clientMediaType = null)`. `$file` — поток или путь к файлу (открывается лениво). `getStream()`, `moveTo(string $targetPath)` (перемещает/копирует, после чего файл недоступен; повторный вызов/ошибка загрузки дают `RuntimeException`), `getSize()`, `getError()`, `getClientFilename()`, `getClientMediaType()`. Допустимые коды ошибок — стандартные `UPLOAD_ERR_*`; размер < 0 — `InvalidArgumentException`.

## PSR-17 фабрики

Все лежат в `Renesans\Http\Message`:

- [`RequestFactory`](src/RequestFactory.php): `createRequest(string $method, $uri): RequestInterface`.
- [`ResponseFactory`](src/ResponseFactory.php): `createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface`.
- [`ServerRequestFactory`](src/ServerRequestFactory.php): `createServerRequest(string $method, $uri, array $serverParams = []): ServerRequestInterface`.
- [`StreamFactory`](src/StreamFactory.php): `createStream(string $content = '')`, `createStreamFromFile(string $filename, string $mode = 'r')` (несозданный/нечитаемый файл или ошибка открытия — `RuntimeException`, пустые аргументы — `InvalidArgumentException`), `createStreamFromResource($resource)`.
- [`UploadedFileFactory`](src/UploadedFileFactory.php): `createUploadedFile(StreamInterface $stream, ?int $size = null, int $error = UPLOAD_ERR_OK, ?string $clientFilename = null, ?string $clientMediaType = null): UploadedFileInterface`.
- [`UriFactory`](src/UriFactory.php): `createUri(string $uri = ''): UriInterface`.

## Особенности поведения

- Все сообщения и URI неизменяемы: `with*()` клонируют объект (кроме случая, когда значение не меняется — тогда возвращается `$this`).
- Заголовки регистронезависимы для поиска, но сохраняют исходное имя при перечислении `getHeaders()`. Невалидные имена и значения с `CR`/`LF` отклоняются `InvalidArgumentException`. Тело в конструкторе строкой создаёт `Stream` со строковым буфером.
- `ServerRequest::getParsedBody()` возвращает `null` по умолчанию; PSR-7-маппинг из `$_POST`/тела выполняет сервер/приложение, а не сам объект.

## Интеграция

Используется [`renesans/http`](../http/README.md), [`renesans/http-client`](../http-client/README.md), [`renesans/application`](../application/README.md), `renesans/manticore`, `renesans/qdrant` и сериализатором. Сервер создаёт запросы через внутренний `ServerRequest::fromTrustedParts()`/`Uri::fromTrustedHttpRequest()` для уже разобранных доверенных частей.

## Тесты

```bash
make test ARGS="--testsuite=HttpMessage"
docker compose exec -T php ./vendor/bin/phpunit packages/http-message/tests
```
