# renesans/orm

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

DataMapper ORM поверх `renesans/database`: атрибутный и XML-маппинг сущностей, `EntityManager`, `UnitOfWork` с identity map и changeset-обновлениями, связи, lazy-прокси и коллекции, `QueryBuilder`, события, `SchemaTool` и консольные команды.

Пространство имён: `Renesans\Orm`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/orm":"0.1.0"}}}'
composer require renesans/orm:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Для работы нужен драйвер БД (`renesans/database-sqlite`, `renesans/database-postgres` или `renesans/database-mysql`).

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\EntityManager;
use Renesans\Orm\SchemaTool;

#[Entity(table: 'users')]
final class User
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[Column(type: 'int')]
    private int $age = 0;

    public function __construct(string $name = '', int $age = 0)
    {
        $this->name = $name;
        $this->age = $age;
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = $name; }
    public function getAge(): int { return $this->age; }
}

$loop = new EventLoop();
Loop::set($loop);

$connection = new ConnectionPool(
    new SqliteDriver(),
    new ConnectionOptions(driver: 'sqlite', database: __DIR__ . '/app.sqlite'),
    null,
    $loop,
);
$em = new EntityManager($connection);

CoroutineRunner::run(static function () use ($em, $connection): void {
    (new SchemaTool($em, [User::class]))->createSchema();

    $user = new User('Alice', 30);
    $em->persist($user);
    $em->flush();

    $loaded = $em->find(User::class, $user->getId());
    $loaded?->setName('Alicia');
    $em->flush();

    $adults = $em->getRepository(User::class)->findBy(['age' => ['$gte' => 18]], ['age' => 'DESC'], 10);

    $connection->close();
}, $loop);

Loop::reset();
```

Операции с пулом соединений должны выполняться внутри корутины; `CoroutineRunner::run()` помогает запустить такой код вне корутины.

## Маппинг сущностей

Класс помечается [`#[Entity(?string $table = null)]`](src/Attribute/Entity.php); имя таблицы по умолчанию — snake_case от короткого имени класса.

Свойства и связи:

- [`#[Column(type: ..., name:, primary:, generated:, nullable:, length:, precision:, scale:, default:, unique:)]`](src/Attribute/Column.php) — типы: `int`, `bigint`, `smallint`, `string`, `text`, `bool`, `float`, `decimal`, `datetime`, `date`, `json`, `binary`, `uuid`; имя колонки по умолчанию — snake_case от свойства; `generated` допустим только вместе с `primary` и целочисленным типом (`int`/`bigint`/`smallint`). Свойства с PHP-типом `BackedEnum` сохраняют backing value (без JSON-кавычек), читаются обратно в enum и поддерживаются в criteria/параметрах запросов.
- [`#[Embedded(?string $prefix = null)]`](src/Attribute/Embedded.php) — встраивает value-object класс в колонки таблицы сущности: свойства value-object с `#[Column]` маппятся в колонки с префиксом (по умолчанию snake_case имени свойства, `prefix: ''` отключает префикс, явный `name` колонки учитывается). Поддерживаются вложенные `#[Embedded]` (префиксы объединяются), nullable embedded-свойства (все его колонки становятся nullable, а при всех `NULL` в БД свойство восстанавливается как `null`), DDL в `SchemaTool` и criteria по dotted-имени свойства (`['home.city' => 'Moscow']`). Внутри embedded-классов не поддерживаются primary/generated/version-колонки, связи и XML-маппинг embedded.
- [`#[OneToOne]`](src/Attribute/OneToOne.php), [`#[ManyToOne]`](src/Attribute/ManyToOne.php), [`#[OneToMany]`](src/Attribute/OneToMany.php), [`#[ManyToMany]`](src/Attribute/ManyToMany.php) — связи с `targetEntity`, владеющей/обратной стороной (`mappedBy`/`inversedBy`), `cascade` (`persist`, `remove`, `merge`, `refresh`, `detach`, `all`), `fetch` (`lazy`/`eager`), `orphanRemoval`, `orderBy`, параметрами join-таблицы для ManyToMany.
- [`#[Version]`](src/Attribute/Version.php) — оптимистическая блокировка вместе с числовым `#[Column]`; конфликт версий при `flush()` бросает `OptimisticLockException`.

Поддерживается XML-маппинг через [`XmlMappingLoader`](src/Metadata/Xml/XmlMappingLoader.php) (путь в `orm.xml_mappings`; корневой элемент `<entities>`, внутри `<entity name="...">` с `<id>`, `<field>`, `<version>`, `<one-to-one>`, `<one-to-many>`, `<many-to-one>`, `<many-to-many>`).

## EntityManager и репозиторий

- `find(string $class, mixed $id): ?object`, `findAll()`, `findBy($class, $criteria, $orderBy, $limit, $offset)`, `findOneBy()`;
- `persist()`, `remove()`, `detach()`, `refresh()`, `contains()`, `clear()`, `flush()`;
- `getReference(string $class, mixed $id): object` — ленивый прокси; для `final`-сущностей или невозможности сгенерировать прокси выполняется eager-загрузка, при отсутствии записи — `EntityNotFoundException`;
- `initializeProxy(object $proxy)`;
- `getRepository(string $class): EntityRepositoryInterface` — по умолчанию `EntityRepository`
  (`Entity`, `EntityRepository`, `ServiceEntityRepository`) с методами `find`, `findAll`,
  `findBy`, `findOneBy`, `count`, `save`, `remove`, `paginate`, `getEntityManager`,
  `getClassName`, `getMetadata`; кастомный класс задаётся `#[Entity(repositoryClass: MyRepo::class)]`
  и должен реализовывать `EntityRepositoryInterface` (конструктор с `EntityManager` и/или
  `ClassMetadata` поддерживается). Экземпляры репозиториев кэшируются.
- `transaction(callable $callback)` / `wrapInTransaction()` — выполняет callback в транзакции соединения и передаёт `EntityManager`;
- `getClassMetadata()`, `getMetadataFactory()`, `getEventManager()`, `getUnitOfWork()`, `getConnection()`, `getEntityClass()`.

Особенности:

- `flush()` автоматически оборачивает изменения в транзакцию соединения, если она ещё не начата; для managed-сущностей генерирует `UPDATE` только по изменённым колонкам и пропускается при отсутствии изменений; удаления с конфликтом уникальных/первичных значений выполняются до вставок; удаление+вставка с одним уникальным ключом в одном `flush()` поддерживаются. Перестановка уникальных значений между двумя `UPDATE` в одном `flush()` автоматически не разрешается (ограничение БД). Для сущностей с явными идентификаторами, одинаковым набором колонок и без зависимостей внутри пачки (и без `PRE_PERSIST`/`POST_PERSIST`-слушателей) вставки объединяются в один multi-row `INSERT`; сущности с generated-идентификаторами и зависимостями вставляются построчно. При ошибке `flush()` состояние UnitOfWork (снимки, identity map, новые сущности и отложенные изменения) откатывается, благодаря чему повторный `flush()` после устранения причины сбоя продолжает работу.
- Связи загружаются батчами без N+1: при обращении к одной lazy-коллекции `OneToMany`/`ManyToMany` догружаются коллекции всех уже гидратированных владельцев того же типа запросами `WHERE fk IN (...)` с чанкингом по 500 параметров; eager-коллекции, eager to-one (включая `final`-цели) и inverse `OneToOne` также загружаются пачкой на уровне `findBy()`/`Query`; lazy to-one прокси инициализируются батчем по `WHERE id IN (...)` с сохранением identity map, фильтров/порядка, циклов и обратных ссылок.
- Soft-delete цели фильтруются в `OneToMany`, `ManyToMany`, lazy/eager to-one, inverse `OneToOne` и прокси; `ManyToMany` поддерживает `orderBy` (в атрибуте и XML).
- Прокси для отсутствующей/удалённой записи не остаётся в identity map и повторно бросает `EntityNotFoundException`; флаг инициализации ставится только после успешной гидрации.
- `#[Embedded]` маппит value-object поля в колонки таблицы; `SchemaTool` и `OrmSchemaDiffer` видят их как обычные колонки.
- Criteria (`findBy`/`findOneBy`/`count` и `QueryBuilder::whereCriteria/andWhereCriteria/orWhereCriteria`)
  поддерживают значения, `null` (`IS NULL`), массивы (`IN (...)`), объекты связей, dotted-пути
  embedded-полей (`home.geo.lat`), операторы `=`, `!=`, `<>`, `>`, `>=`, `<`, `<=`, `IN`,
  `NOT IN`, `LIKE`, `NOT LIKE`, `IS NULL`, `IS NOT NULL`, `BETWEEN`, `NOT BETWEEN` (формы
  `['field' => ['>=' => 5, '<' => 10]]`, алиасы `$gte/$in/...`), а также группы `OR`/`AND`
  (`['OR' => [['a' => 1], ['b' => 2]]]`). Сортировка — `['field' => 'ASC'|'DESC']`.
- **Пагинация:** `EntityManager::paginate(string $class, array $criteria = [], int $page = 1,
  int $perPage = 20, ?array $orderBy = null, array $options = []): Paginator` и
  `EntityRepository::paginate(...)`/`Query::paginate(...)`; `Paginator` (реализует
  `PaginatorInterface`, `JsonSerializable`, `IteratorAggregate`): `getItems()/items()`,
  `getTotal()`, `getPage()`, `getPerPage()`, `getLastPage()`, `getOffset()`, `hasNextPage()`,
  `hasPreviousPage()`, `getNextPage()`, `getPreviousPage()`, `isEmpty()`, `count()`, `getPath()`,
  `getQuery()`, `getPageParameter()`, `getPageUrl(int $page)`, `getUrls()`, `toArray()`.
  Опции: `withDeleted`, `onlyDeleted`, `maxPerPage` (≤ `Paginator::MAX_PER_PAGE` = 100),
  `path`, `query`, `pageParameter`. Значения `page < 1`, `perPage < 1` или больше лимита дают
  `OrmException`.
- **Soft delete:** `SoftDeletableInterface` (`getDeletedAt(): ?DateTimeImmutable`,
  `setDeletedAt(?DateTimeImmutable)`, `isDeleted()`) + `SoftDeletableTrait` (или
  `SoftDeletableEntity`) и nullable-свойство с `#[SoftDelete]`. `remove()` превращается в
  установку даты удаления, `EntityManager::restore($entity)` возвращает сущность; запросы по
  умолчанию исключают удалённые, `withDeleted()`/`onlyDeleted()` и опции
  `['withDeleted' => true]`, `['onlyDeleted' => true]` управляют выборкой.
- **Bulk DML:** `QueryBuilder::set(string $field, mixed $value)->update(): int` и
  `->delete(): int` выполняют `UPDATE`/`DELETE` по текущим условиям и возвращают число затронутых
  строк. Bulk-операции обходят UnitOfWork, события, каскады и identity map — при необходимости
  вызывайте `EntityManager::clear()`/`detach()`.
- События `EventManager`: `PRE_PERSIST`, `POST_PERSIST`, `PRE_UPDATE`, `POST_UPDATE`, `PRE_REMOVE`, `POST_REMOVE`, `POST_LOAD`, `PRE_FLUSH`, `POST_FLUSH`, `ON_CLEAR`; слушатель получает `($entity, $em)`. Регистрация: `addEventListener()`, `removeEventListener()`, `hasListeners()`, `clear()`. Для батч-гидрации `POST_LOAD` отправляется после завершения батча и заполнения eager-связей.

## QueryBuilder и Query

```php
use Renesans\Orm\QueryBuilder;

$users = (new QueryBuilder($em, User::class, 'e'))
    ->where('e.name LIKE :name')
    ->andWhere('e.age >= ?', 18)
    ->setParameter('name', 'A%')
    ->orderBy('e.age', 'DESC')
    ->setFirstResult(0)
    ->setMaxResults(20)
    ->getResult();
```

Методы `QueryBuilder`: `select()`, `addSelect()`, `join()`, `innerJoin()`, `leftJoin()`, `where()`,
`andWhere()`, `orWhere()`, `setParameters()`, `setParameter()`, `orderBy()`, `addOrderBy()`,
`groupBy()`, `addGroupBy()`, `having()`, `andHaving()`, `orHaving()`, `setFirstResult()`,
`setMaxResults()`, `withDeleted()`, `onlyDeleted()`, `whereCriteria()`, `andWhereCriteria()`,
`orWhereCriteria()`, `set()`, `update()`, `delete()`, `paginate()`, `getQuery()`, `getSQL()`,
`getParameters()`, `getResult()`, `getOneOrNullResult()`, `getArrayResult()`,
`getScalarResult()`, `getSingleScalarResult()`.

Идентификаторы вида `alias.property` в выражениях заменяются на нужные колонки и экранируются; именованные `:param` и позиционные `?` параметры нормализуются в позиционные. `Query` дополнительно предоставляет `execute()` (псевдоним `getResult()`), `getSQL()`, `getParameters()`. Параметры-массивы и объекты не поддерживаются (кроме преобразования `DateTimeInterface` и `BackedEnum`). При выборке корневых сущностей с `JOIN` к to-many связи дубли строк устраняются: подзапрос с `ROW_NUMBER()` выбирает уникальные идентификаторы корня с учётом сортировки по полям joined-таблиц, а внешний запрос догружает сущности в этом порядке; `count()`/`paginate()` считают и страничнируют уникальные корневые сущности.

## SchemaTool, команды и сервис-провайдер

- [`SchemaTool`](src/SchemaTool.php) — `createSchema()`, `dropSchema()`, `getCreateSql()`, `getDropSql()`, `getCreateTableSql()`, `getColumnDefinitions()`, `getEntityTableNames()`, `getJoinTableNames()`, `isJoinTable()`; генерирует `CREATE TABLE IF NOT EXISTS` под PostgreSQL, MySQL и SQLite, включая join-таблицы ManyToMany.
- Команды: `orm:schema:create [--sql]`, `orm:schema:drop [--sql]`, `make:entity <ClassName> [--table=] [--path=] [--force]`.
- [`OrmServiceProvider`](../application-bindings/src/Orm/OrmServiceProvider.php) (также доступен как `Renesans\Bindings\Orm\Provider\OrmServiceProvider`) регистрирует в DI: пулы соединений под именами `<name>`, `database.connection.<name>`, `db.<name>`, `database.default`, а также `ConnectionInterface`, `ConnectionPool`, `MetadataFactory`, `EventManager`, `EntityManager`, `SchemaTool` (и `XmlMappingLoader`, если заданы XML-маппинги). Пулы закрываются при `shutdown` приложения.

Конфигурация:

```php
'database' => [
    'default' => 'sqlite',
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => __DIR__ . '/app.sqlite',
            'pool' => ['max_connections' => 10],
        ],
    ],
],
'orm' => [
    'classes' => [User::class],
    'xml_mappings' => __DIR__ . '/config/orm', // каталог или список файлов/каталогов
],
```

Поддерживаемые драйверы: `pgsql`/`postgres`/`postgresql`, `mysql`/`mariadb`, `sqlite`/`sqlite3`. Если `orm.xml_mappings` не задан, проверяется каталог `basePath('config/orm')`.

## Внутреннее устройство

- `EntityManager` остаётся фасадом публичного API, а гидрация, батчевые коллекции, inverse one-to-one и ленивые прокси вынесены в `Renesans\Orm\Internal\Hydrator`, `CollectionLoader`, `InverseOneToOneLoader` и `ProxyLoader`; общие ключи ассоциаций — в `AssociationKey`.
- `UnitOfWork` хранит изменяемое состояние в `UnitOfWorkState`, а расчёт changeset, SQL-персистентность (insert/update/delete, multi-row insert, optimistic lock) и синхронизация ManyToMany join-таблиц разнесены по `ChangeSetComputer`, `EntityPersister`, `JoinSnapshot` и `JoinSynchronizer`.
- Метаморфизм метаданных разделён на `MetadataReflection` (рефлексия/атрибуты), `AssociationMetadataFactory` (сборка и валидация связей) и `MetadataFactory` (кэш и сборка `ClassMetadata`); XML-маппинг — на `XmlMappingLoader` (кэш/индекс), `XmlMappingParser` (разбор файлов) и `XmlMappingReader` (чтение атрибутов/элементов). Публичные классы и их API сохранены.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/orm/tests
# или из корня
make test ARGS="--testsuite=Orm"
```
