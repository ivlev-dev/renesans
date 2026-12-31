# renesans/reflection

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Кэш метаданных рефлексии PHP: классы, методы, свойства, функции, параметры, типы и атрибуты. In-memory кэш и опциональный файловый кэш для повторного использования между процессами.

Пространство имён: `Renesans\Reflection`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/reflection":"0.1.0"}}}'
composer require renesans/reflection:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Reflection\ReflectionCache;

$cache = new ReflectionCache(__DIR__ . '/var/cache/reflection');

$class = $cache->class(App\DTO\User::class);

$class->name;            // полное имя класса
$class->shortName;       // короткое имя
$class->parent;          // имя родителя или null
$class->interfaces;      // list<string>
$class->traits;          // list<string>
$class->isFinal;
$class->isInstantiable;
$class->constructor;     // ?MethodMetadata

$method = $class->getMethod('getName');
$property = $class->getProperty('name');

if ($class->hasAttribute(App\Attribute\Marker::class)) {
    $attribute = $class->getAttribute(App\Attribute\Marker::class);
    $args = $attribute?->arguments;
}
```

Без аргумента `new ReflectionCache()` используется только память. Второй аргумент `new ReflectionCache(?string $cacheDir = null, array $allowedClasses = [])` — явный список классов, объекты которых разрешено восстанавливать из сериализованных значений метаданных (по умолчанию `[]`). Скаляры, массивы и `enum` работают всегда; объекты других классов в значениях по умолчанию и аргументах атрибутов требуют указания класса в `$allowedClasses`, иначе декодирование отклоняется с `MetadataException` без инстанцирования объекта.

## API

[`ReflectionCache`](src/ReflectionCache.php):

- `class(string $class): ClassMetadata` — метаданные класса/интерфейса/трейта/enum; ведущий `\` нормализуется, имена регистронезависимы;
- `method(string $class, string $method): MethodMetadata`, `property(string $class, string $property): PropertyMetadata`, `function(string $function): FunctionMetadata`;
- `warmUp(iterable $classes): void` — прогреть классы вместе с методами и свойствами;
- `hasClass(string $class): bool` — проверяет память и файловый кэш;
- `clear(): void` — очищает память и удаляет только собственные файлы кэша (`renesans_reflection_*.cache`, legacy `.php` и `.tmp`), чужие файлы в каталоге не трогает;
- `getMemoryCount(): int`, `getCacheDir(): ?string`.

Метаданные — неизменяемые value-объекты:

- [`ClassMetadata`](src/ClassMetadata.php) — `name`, `namespace`, `shortName`, `fileName`, флаги `isAbstract`/`isFinal`/`isInterface`/`isTrait`/`isEnum`/`isInstantiable`, `parent`, `interfaces`, `traits`, `constructor`, `methods`, `properties`, `attributes`; методы `getMethod()`, `getProperty()`, `hasAttribute()`, `getAttribute()`, `getAttributes()`, `toArray()`, `fromArray()`.
- [`MethodMetadata`](src/MethodMetadata.php) — `name`, `declaringClass`, флаги видимости/статуса, `parameters`, `returnType`, `attributes`, `isConstructor`, `returnsReference`.
- [`PropertyMetadata`](src/PropertyMetadata.php) — `name`, `declaringClass`, видимость, `isStatic`, `isReadonly`, `isPromoted`, `type`, `hasDefaultValue`, `defaultValue`, `attributes`.
- [`ParameterMetadata`](src/ParameterMetadata.php) — `name`, `position`, `type`, `allowsNull`, `isOptional`, `isVariadic`, `isPromoted`, `hasDefaultValue`, `defaultValue`, `attributes`.
- [`FunctionMetadata`](src/FunctionMetadata.php) — `name`, `namespace`, `shortName`, `parameters`, `returnType`, `attributes`.
- [`TypeMetadata`](src/TypeMetadata.php) — `kind` (`named`/`union`/`intersection`), `name`, `isBuiltin`, `allowsNull`, `members`; `getName()`, `isClass()`, `getClassNames()`.
- [`AttributeMetadata`](src/AttributeMetadata.php) — `name`, `arguments`; `instantiate(): object`, `getArgument(string|int $key, mixed $default = null)`.

## Файловый кэш

- `ClassMetadata::fromArray()`, `MethodMetadata::fromArray()`, `PropertyMetadata::fromArray()`, `ParameterMetadata::fromArray()`, `FunctionMetadata::fromArray()`, `AttributeMetadata::fromArray()` принимают необязательный второй аргумент `array $allowedClasses = []`, который прокидывается в `ValueCodec` для сериализованных объектов.
- `ReflectionCache::__construct()` принимает `$allowedClasses` и передаёт его в `fromArray()` при чтении файлов кэша; при недопустимом классе запись кэша считается повреждённой и перестраивается из рефлексии.
- В файл кэшируется полный `ClassMetadata` класса (включая собственные методы, свойства, конструктор и атрибуты); inherited-методы/свойства и функции при необходимости строятся рефлексией и складываются в память. `constructor` не дублируется в сериализованных `methods`.
- Файл кэша — сериализованные данные (`renesans_reflection_<sha256(key)>.cache`), которые читаются через `unserialize(..., ['allowed_classes' => false])` с проверкой отсутствия объектов и **никогда не исполняются как PHP**. Запись атомарная: временный файл + `rename()`.
- Запись переиспользуется, только если совпадает версия формата (3), ключ, фактический путь `fileName` загруженного класса, `mtime`, размер и SHA-256 содержимого исходника. Изменение пути исходника или содержимого (включая правку того же размера в ту же секунду) перестраивает кэш; `hasClass()` запоминает декодированный результат в памяти.
- Каталог создаётся лениво при первой записи с правами `0700`, файлы — `0600`; при чтении проверяются владелец (fail-closed без `ext-posix`), права каталога и файла (никакого доступа для группы/остальных), размер и чтение через один дескриптор с `fstat`. `AttributeMetadata::instantiate()` допускает только существующие классы с `#[Attribute]`. Неподходящие файлы игнорируются и пересобираются. `ValueCodec::encode()` и `TypeMetadata::fromArray()` ограничивают глубину вложенности; `fromArray()` строго проверяет типы полей. Ошибки файловой системы (недоступный каталог, сбой записи/переименования, повреждённый кэш) не ломают работу: кэш деградирует до in-memory, повреждённые записи пересобираются.
- Для встроенных/анонимных классов без файла (`fileName === false`) проверка по `mtime`/размеру не выполняется.

## Исключения

- `ClassNotFoundException` — класс/интерфейс/трейт/enum не найден или пустое имя;
- `MemberNotFoundException` — метод, свойство или функция не найдена (включая обращение к private-методу или private-свойству родителя через имя потомка);
- `MetadataException` — ошибка десериализации/валидации метаданных (`fromArray`).

## Интеграция

`ReflectionCache` используется пакетами `renesans/validation` (опционально в `Validator`) и `renesans/orm` (`MetadataFactory`); его можно передавать как зависимость для разделения общего кэша.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/reflection/tests
# или из корня
make test ARGS="--testsuite=Reflection"
```
