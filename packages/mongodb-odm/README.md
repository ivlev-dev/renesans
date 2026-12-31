# renesans/mongodb-odm

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Базовый ODM поверх `renesans/mongodb`: атрибутный маппинг документов, `DocumentManager` с identity map и changeset-обновлениями, ссылки и репозиторий.

Пространство имён: `Renesans\MongoDb\Odm`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/mongodb-odm":"0.1.0"}}}'
composer require renesans/mongodb-odm:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\Loop;
use Renesans\MongoDb\MongoClient;
use Renesans\MongoDb\MongoClientOptions;
use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;
use Renesans\MongoDb\Odm\DocumentManager;
use function Renesans\Coroutine\async;

#[Document('users')]
final class User
{
    #[Id]
    public string $id;

    #[Field]
    public string $name = '';

    #[Field(name: 'age_years')]
    public int $age = 0;
}

$client = new MongoClient(new MongoClientOptions(host: 'mongo', username: 'renesans', password: 'renesans'));
$manager = new DocumentManager($client, 'app');

async(static function () use ($manager): void {
    $user = new User();
    $user->name = 'Alice';
    $user->age = 30;

    $manager->persist($user);
    $manager->flush();

    $found = $manager->find(User::class, $user->id);
    $found->age = 31;
    $manager->flush();

    $users = $manager->getRepository(User::class)->findBy(['age' => ['$gte' => 18]], sort: ['name' => 1]);
});

Loop::run();
```

## Атрибуты

- [`#[Document(?string $collection = null)]`](src/Attribute/Document.php) — класс-документ; коллекция по умолчанию — короткое имя класса.
- [`#[Id]`](src/Attribute/Id.php) — ровно одно свойство идентификатора; поддерживаются `string` (генерируется 24-символьная hex-строка ObjectId), `?ObjectId` (генерируется `ObjectId`) и `int` (значение задаётся до `persist`, генерация `int` невозможна). Другие типы отклоняются `MetadataFactory`. Изменение `_id` managed-документа запрещено; `flush()` проверяет `matchedCount`.
- [`#[Field(?string $name = null)]`](src/Attribute/Field.php) — маппинг свойства на поле; по умолчанию имя совпадает с именем свойства.
- [`#[Reference(string $targetDocument, ?string $name = null, bool $many = false)]`](src/Attribute/Reference.php) — ссылка на другой документ: хранится `_id` (или список `_id` при `many: true`), при гидрации объект(ы) подгружаются через `DocumentManager::find()`.

Статические и немаркированные свойства игнорируются; наследуемые свойства поддерживаются. Метаданные валидируются [`MetadataFactory`](src/MetadataFactory.php): одно `#[Id]`, запрет сочетания `#[Id]`/`#[Field]`/`#[Reference]`, уникальность имён полей, допустимые имена коллекций, существование целевого класса ссылки.

## DocumentManager

- `find(string $class, mixed $id): ?object`, `findAll()`, `findBy(string $class, array $criteria = [], ?int $limit = null, ?int $offset = null, array $sort = [])`, `findOneBy()`, `count()`;
- `persist(object $document)`, `remove(object $document)`, `flush()`, `clear()`, `contains(object $document)`;
- `getRepository(string $class): DocumentRepository` (`find`, `findAll`, `findBy`, `findOneBy`, `count`, `getClass`, `getDocumentManager`);
- `getMetadata(string $class): ClassMetadata`, `getClient()`, `getDatabaseName()`.

Criteria и sort маппятся с имён свойств на имена полей (например, `age` -> `age_years`). Для защиты от operator injection разрешён только явный allowlist: логические `$and`/`$or`/`$nor` и condition-операторы `$eq`, `$ne`, `$gt`, `$gte`, `$lt`, `$lte`, `$in`, `$nin`, `$exists`, `$size`, `$type`, `$regex`, `$options`; `$where`, `$expr`, любые неизвестные `$`-ключи (включая вложенные в значения) и неизвестные поля отклоняются `OdmException`; sort допускает только `$meta`. Поиск по `id` и hex-строке `ObjectId` нормализуется.

## Особенности поведения

- Identity map: повторный `find()` в пределах менеджера возвращает тот же экземпляр; ссылки на документы слабые (`WeakReference`/`WeakMap`), поэтому менеджер не удерживает объекты в памяти; `clear()` сбрасывает identity map и состояния.
- `flush()` вставляет новые документы, для управляемых документов вычисляет changeset по снимку и обновляет только изменившиеся поля через `$set`; если изменений нет — запрос не выполняется. Вставка/обновление выполняются по одному документу.
- При гидрации конструктор класса не вызывается: свойства заполняются рефлексией (поддерживаются `readonly`, protected и private свойства, включая унаследованные).
- `DateTimeInterface` при чтении преобразуется в `DateTimeImmutable`; вложенные массивы/скаляры сохраняются как BSON-документы/значения.
- Ссылки подгружаются жадно при гидрации документов (не лениво); отсутствующий по id объект в одиночной ссылке даёт `null`, в `many` — пропускается.
- `remove()` не удаляет документ до `flush()`; повторный `persist()` отменяет запланированное удаление.
- Операции требуют корутины (используется `renesans/mongodb`). Ошибки маппинга — `Renesans\MongoDb\Odm\Exception\OdmException`.

## Тесты

Интеграционные тесты требуют `mongo` из `docker-compose.yml`.

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/mongodb-odm/tests
# или из корня
make test ARGS="--testsuite=MongoDbOdm"
```
