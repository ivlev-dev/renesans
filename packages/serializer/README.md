# renesans/serializer

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Типизированная сериализация и десериализация JSON/XML в DTO, а также маппинг PSR-7 `ServerRequest` в DTO с опциональной валидацией.

Пространство имён: `Renesans\Serializer`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/serializer":"0.1.0"}}}'
composer require renesans/serializer:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: `ext-dom`, `ext-libxml`, PSR-7 (`psr/http-message`), `renesans/http-message`, `renesans/validation`, `renesans/reflection`.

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

$denormalizer = new Denormalizer();
$user = $denormalizer->denormalizeJson(
    '{"id":7,"user_name":"Alice","tags":[{"name":"vip","weight":3}],"createdAt":"2026-01-02","unknown":"ignored"}',
    UserDto::class,
);

$normalizer = new Normalizer();
$json = $normalizer->normalizeJson($user);
$array = $normalizer->normalize($user);
```

Строгий режим `new Denormalizer(strict: true)` отклоняет неизвестные поля через `MappingException`.

## Атрибуты

- [`SerializedName(string $name)`](src/Attribute/SerializedName.php) — имя ключа в JSON/XML.
- [`Ignore`](src/Attribute/Ignore.php) — исключить свойство из нормализации и десериализации.
- [`CollectionOf(string $class)`](src/Attribute/CollectionOf.php) — десериализовать элементы `array`-свойства в указанный класс.
- [`DateTimeFormat(string $format = DateTimeInterface::ATOM)`](src/Attribute/DateTimeFormat.php) — формат даты/времени для свойства.
- [`XmlRoot(string $name)`](src/Attribute/XmlRoot.php) — корневой элемент при XML-сериализации; по умолчанию короткое имя класса.
- [`XmlAttribute(?string $name = null)`](src/Attribute/XmlAttribute.php) — свойство-атрибут XML (`@name` во внутреннем представлении).
- [`XmlValue`](src/Attribute/XmlValue.php) — текстовое содержимое элемента (`#text`).
- [`XmlList(string $item, ?string $wrapper = null)`](src/Attribute/XmlList.php) — список элементов: без wrapper повторяющиеся `<item>`, с wrapper — `<wrapper><item>...</item></wrapper>`.

## Классы и методы

- [`Denormalizer`](src/Denormalizer.php):
  - `denormalize(array $data, string $class, bool $xml = false): object`;
  - `denormalizeJson(string $json, string $class): object`;
  - `denormalizeXml(string $xml, string $class): object`.

  Свойства заполняются без вызова конструктора (рефлексией, поддерживаются `readonly` и приватные свойства иерархии). Отсутствующие поля не трогаются (остаются значения по умолчанию/неинициализированными). Поддерживаются скалярные типы с приведением (`int`, `float`, `string`, `bool`, `'true'`/`'false'`), `null`, `array`, `object`, `iterable`, `callable`, enum (`BackedEnum` по значению, `UnitEnum` по имени), `DateTimeInterface` (`DateTimeImmutable`), вложенные классы, коллекции `CollectionOf`, union-типы. Для XML скалярное значение класса превращается в `['#text' => ...]`, а `XmlAttribute`/`XmlValue`/`XmlList` учитываются при чтении. Пустое/nullable поле: `null` записывается только в nullable-свойство.

- [`Normalizer`](src/Normalizer.php):
  - `normalize(mixed $value, bool $xml = false): mixed` — рекурсивно превращает объект/массив/дату/enum в массивы/скаляры;
  - `normalizeJson(object $object): string` — JSON без экранирования Unicode и `/`;
  - `normalizeXml(object $object): string` — XML с корнем из `#[XmlRoot]` (по умолчанию короткое имя класса).

  Неинициализированные свойства пропускаются, `DateTimeInterface` форматируется (по умолчанию ATOM), `BackedEnum` -> значение, `UnitEnum` -> имя. Обнаружение циклических ссылок бросает `MappingException`.

- [`JsonDecoder`](src/JsonDecoder.php) — `decodeArray(string $json): array` (объект или массив верхнего уровня); ошибки JSON -> `MalformedPayloadException`.
- [`JsonEncoder`](src/JsonEncoder.php) — `encodeArray(mixed $data): string`.
- [`XmlDecoder`](src/XmlDecoder.php) — `decode(string $xml): array`: атрибуты как `@name`, текст как `#text`, повторяющиеся дочерние элементы — списки. Запрещены `<!DOCTYPE` и `<!ENTITY`, пустой XML и синтаксические ошибки отклоняются `MalformedPayloadException`.
- [`XmlEncoder`](src/XmlEncoder.php) — `encode(array $data, string $root = 'root'): string`: ключи `@attr`, `#text`, списки, проверка имён элементов/атрибутов.
- [`RequestMapper`](src/RequestMapper.php) — маппинг PSR-7 `ServerRequestInterface`:
  - конструктор `(?Validator $validator = null, ?Denormalizer $denormalizer = null)`;
  - `parse(ServerRequestInterface $request): array`;
  - `map(ServerRequestInterface $request, string $class): object`;
  - `mapAndValidate(ServerRequestInterface $request, string $class, ?array $groups = null): object` — требует настроенный `Validator`, иначе `LogicException`, при ошибках бросает `ValidationException`;
  - `mapJson(string $json, string $class): object`, `mapXml(string $xml, string $class): object`;
  - `getValidator()`, `getDenormalizer()`.

  `Content-Type` определяет формат: `application/json` и `*+json` — JSON; `application/xml`, `text/xml`, `*+xml` — XML; параметры вроде `; charset=utf-8` учитываются, регистр не важен. Остальные/пустой `Content-Type` -> `UnsupportedMediaTypeException` (`getContentType()`). Пустое тело -> `MalformedPayloadException`.

## Интеграция с валидацией

DTO может содержать атрибуты `Renesans\Validation\Attribute\*`; `RequestMapper::mapAndValidate()` сначала маппит тело запроса, затем валидирует объект (включая `#[Valid]`-вложенные DTO) и возвращает его либо бросает `ValidationException` с `ValidationResult`.

## Исключения

- `MappingException` — ошибка преобразования типов/структуры DTO, цикл, ошибка кодирования;
- `MalformedPayloadException` — некорректный JSON/XML или пустое тело;
- `UnsupportedMediaTypeException` — неподдерживаемый `Content-Type`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/serializer/tests
# или из корня
make test ARGS="--testsuite=Serializer"
```
