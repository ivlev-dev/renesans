# Сериализация JSON/XML и маппинг запросов

Пакет: [`renesans/serializer`](https://github.com/ivlev-dev/renesans/blob/main/packages/serializer/README.md). Пространство имён
`Renesans\Serializer`. Типизированная сериализация/десериализация DTO и маппинг PSR-7
`ServerRequestInterface` с опциональной валидацией.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Serializer\Attribute\CollectionOf;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Attribute\Ignore;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Serializer\Denormalizer;
use Renesans\Serializer\Normalizer;

final class TagDto
{
    public string $name;
    public int $weight = 0;
}

final class UserDto
{
    public int $id;

    #[SerializedName('user_name')]
    public string $name;

    public ?string $email = null;

    #[CollectionOf(TagDto::class)]
    public array $tags = [];

    #[DateTimeFormat('Y-m-d')]
    public ?DateTimeImmutable $createdAt = null;

    #[Ignore]
    public string $internal = 'secret';
}

$user = (new Denormalizer())->denormalizeJson(
    '{"id":7,"user_name":"Alice","tags":[{"name":"vip","weight":3}],"createdAt":"2026-01-02","unknown":"ignored"}',
    UserDto::class,
);

$json = (new Normalizer())->normalizeJson($user);
$array = (new Normalizer())->normalize($user);
```

`new Denormalizer(strict: true)` отклоняет неизвестные поля через `MappingException`. Свойства
заполняются рефлексией без вызова конструктора (поддерживаются `readonly`, приватные свойства и
иерархия). Отсутствующие поля не трогаются. Скалярные типы приводятся (`int`, `float`, `string`,
`bool`), поддерживаются `null`, `array`, `iterable`, enum (`BackedEnum` по значению, `UnitEnum` по
имени), `DateTimeInterface` (`DateTimeImmutable`), вложенные классы, коллекции `CollectionOf` и
union-типы.

## Атрибуты

- `SerializedName(string $name)` — имя ключа в JSON/XML.
- `Ignore` — исключить свойство из нормализации и десериализации.
- `CollectionOf(string $class)` — десериализовать элементы `array` в указанный класс.
- `DateTimeFormat(string $format = DateTimeInterface::ATOM)` — формат даты/времени свойства.
- `XmlRoot(string $name)` — корневой элемент XML (по умолчанию короткое имя класса).
- `XmlAttribute(?string $name = null)` — XML-атрибут (`@name` во внутреннем массиве).
- `XmlValue` — текстовое содержимое (`#text`).
- `XmlList(string $item, ?string $wrapper = null)` — список элементов XML.

## XML и потоковые декодеры

`Denormalizer::denormalizeXml(string $xml, string $class)` и `Normalizer::normalizeXml(object $object)`
работают с атрибутами `Xml*`. `JsonDecoder`/`JsonEncoder` и `XmlDecoder`/`XmlEncoder` дают
низкоуровневые `decodeArray`/`encodeArray`/`decode`/`encode`. `XmlDecoder` отклоняет `<!DOCTYPE` и
`<!ENTITY` (`MalformedPayloadException`); повторяющиеся дочерние элементы становятся списками,
атрибуты — ключами `@name`, текст — `#text`.

`Renesans\Serializer\Streaming\*` содержит потоковые декодеры для больших JSON/XML-потоков; для
HTTP-запросов в памяти обычно достаточно `RequestMapper`.

## Маппинг HTTP-запроса

```php
use Renesans\Serializer\RequestMapper;
use Renesans\Validation\Validator;

$mapper = new RequestMapper(new Validator());

$dto = $mapper->map($request, UserDto::class);
$validated = $mapper->mapAndValidate($request, UserDto::class, ['default']);

$fromJson = $mapper->mapJson($json, UserDto::class);
$fromXml = $mapper->mapXml($xml, UserDto::class);
```

`RequestMapper` определяет формат по `Content-Type`: `application/json`/`*+json` — JSON,
`application/xml`/`text/xml`/`*+xml` — XML (параметры `charset` и регистр учитываются). Пустое тело —
`MalformedPayloadException`, неподдерживаемый тип — `UnsupportedMediaTypeException` (`getContentType()`).
`mapAndValidate()` требует переданный `Validator` (иначе `LogicException`) и при ошибках бросает
`ValidationException` с `ValidationResult`; поддерживаются вложенные `#[Valid]`-DTO.

## Исключения

`MappingException` (ошибка преобразования типов/структуры, цикл, кодирование),
`MalformedPayloadException` (битый JSON/XML, пустое тело), `UnsupportedMediaTypeException`.

## Ограничения

- `Denormalizer` не вызывает конструкторы и не поддерживает сеттеры/фабрики — только свойства.
- `CollectionOf` работает с `array`-свойствами; вложенные коллекции произвольной глубины требуют
  явных типов/DTO.
- XML-декодер не раскрывает внешние сущности и запрещает DOCTYPE/ENTITY; это намеренно.
- Потоковые декодеры ориентированы на большие документы и возвращают массивы/поток объектов, а не
  магически восстанавливают произвольные графы объектов.
- `strict`-режим `Denormalizer` обязателен, если нужно отклонять лишние поля; по умолчанию они
  игнорируются.
- Нет встроенной поддержки `multipart/form-data` — для загрузок используйте PSR-7
  `UploadedFileInterface` и `renesans/filesystem`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/serializer/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/serializer
```
