# renesans/orm

DataMapper ORM поверх `renesans/database`: атрибутный и XML-маппинг сущностей, `EntityManager`, `UnitOfWork` с identity map и changeset-обновлениями, связи, lazy-прокси и коллекции, `QueryBuilder`, события, `SchemaTool` и консольные команды.

Пространство имён: `Renesans\Orm`.

## Установка

```bash
composer require renesans/orm
```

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

- [`#[Column(type: ..., name:, primary:, generated:, nullable:, length:, precision:, scale:, default:, unique:)]`](src/Attribute/Column.php) — типы: `int`, `bigint`, `smallint`, `string`, `text`, `bool`, `float`, `decimal`, `datetime`, `date`, `json`, `binary`, `uuid`; имя колонки по умолчанию — snake_case от свойства; `generated` допустим только вместе с `primary`.
- [`#[Embedded(?string $prefix = null)]`](src/Attribute/Embedded.php) — атрибут объявлен, но в текущей версии `MetadataFactory` просто пропускает помеченные им свойства и не маппит вложенные поля во встроенные колонки.
- [`#[OneToOne]`](src/Attribute/OneToOne.php), [`#[ManyToOne]`](src/Attribute/ManyToOne.php), [`#[OneToMany]`](src/Attribute/OneToMany.php), [`#[ManyToMany]`](src/Attribute/ManyToMany.php) — связи с `targetEntity`, владеющей/обратной стороной (`mappedBy`/`inversedBy`), `cascade` (`persist`, `remove`, `merge`, `refresh`, `detach`, `all`), `fetch` (`lazy`/`eager`), `orphanRemoval`, `orderBy`, параметрами join-таблицы для ManyToMany.
- [`#[Version]`](src/Attribute/Version.php) — оптимистическая блокировка вместе с числовым `#[Column]`; конфликт версий при `flush()` бросает `OptimisticLockException`.

Поддерживается XML-маппинг через [`XmlMappingLoader`](src/Metadata/Xml/XmlMappingLoader.php) (путь в `orm.xml_mappings`; корневой элемент `<entities>`, внутри `<entity name="...">` с `<id>`, `<field>`, `<version>`, `<one-to-one>`, `<one-to-many>`, `<many-to-one>`, `<many-to-many>`).

## EntityManager и репозиторий

- `find(string $class, mixed $id): ?object`, `findAll()`, `findBy($class, $criteria, $orderBy, $limit, $offset)`, `findOneBy()`;
- `persist()`, `remove()`, `detach()`, `refresh()`, `contains()`, `clear()`, `flush()`;
- `getReference(string $class, mixed $id): object` — ленивый прокси; для `final`-сущностей или невозможности сгенерировать прокси выполняется eager-загрузка, при отсутствии записи — `EntityNotFoundException`;
- `initializeProxy(object $proxy)`;
- `getRepository(string $class): EntityRepository` — `find`, `findAll`, `findBy`, `findOneBy`, `count`, `getEntityManager`, `getClassName`;
- `transaction(callable $callback)` / `wrapInTransaction()` — выполняет callback в транзакции соединения и передаёт `EntityManager`;
- `getClassMetadata()`, `getMetadataFactory()`, `getEventManager()`, `getUnitOfWork()`, `getConnection()`, `getEntityClass()`.

Особенности:

- `flush()` автоматически оборачивает изменения в транзакцию соединения, если она ещё не начата; для managed-сущностей генерирует `UPDATE` только по изменённым колонкам и пропускается при отсутствии изменений; insert/update/delete чередуются в порядке зависимостей.
- `findBy()` поддерживает скалярные значения, `null` (`IS NULL`), массивы (`IN (...)`), объекты связей и сортировку `['field' => 'ASC'|'DESC']`; criteria принимают имена свойств или колонок, учитываются `DateTimeInterface` и enum.
- Criteria в `findBy`/`findOneBy` — только простые условия/списки (`=`, `NULL`, `IN`), без операторов `$gt`. Для сложных условий используйте `QueryBuilder`.
- События `EventManager`: `PRE_PERSIST`, `POST_PERSIST`, `PRE_UPDATE`, `POST_UPDATE`, `PRE_REMOVE`, `POST_REMOVE`, `POST_LOAD`, `PRE_FLUSH`, `POST_FLUSH`, `ON_CLEAR`; слушатель получает `($entity, $em)`. Регистрация: `addEventListener()`, `removeEventListener()`, `hasListeners()`, `clear()`.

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

Методы `QueryBuilder`: `select()`, `addSelect()`, `join()`, `innerJoin()`, `leftJoin()`, `where()`, `andWhere()`, `orWhere()`, `setParameters()`, `setParameter()`, `orderBy()`, `addOrderBy()`, `groupBy()`, `addGroupBy()`, `having()`, `andHaving()`, `orHaving()`, `setFirstResult()`, `setMaxResults()`, `getQuery()`, `getSQL()`, `getParameters()`, `getResult()`, `getOneOrNullResult()`, `getArrayResult()`, `getScalarResult()`, `getSingleScalarResult()`.

Идентификаторы вида `alias.property` в выражениях заменяются на нужные колонки и экранируются; именованные `:param` и позиционные `?` параметры нормализуются в позиционные. `Query` дополнительно предоставляет `execute()` (псевдоним `getResult()`), `getSQL()`, `getParameters()`. Параметры-массивы и объекты не поддерживаются (кроме преобразования `DateTimeInterface` и `BackedEnum`).

## SchemaTool, команды и сервис-провайдер

- [`SchemaTool`](src/SchemaTool.php) — `createSchema()`, `dropSchema()`, `getCreateSql()`, `getDropSql()`, `getCreateTableSql()`, `getColumnDefinitions()`, `getEntityTableNames()`, `getJoinTableNames()`, `isJoinTable()`; генерирует `CREATE TABLE IF NOT EXISTS` под PostgreSQL, MySQL и SQLite, включая join-таблицы ManyToMany.
- Команды: `orm:schema:create [--sql]`, `orm:schema:drop [--sql]`, `make:entity <ClassName> [--table=] [--path=] [--force]`.
- [`OrmServiceProvider`](src/OrmServiceProvider.php) (также доступен как `Renesans\Orm\Provider\OrmServiceProvider`) регистрирует в DI: пулы соединений под именами `<name>`, `database.connection.<name>`, `db.<name>`, `database.default`, а также `ConnectionInterface`, `ConnectionPool`, `MetadataFactory`, `EventManager`, `EntityManager`, `SchemaTool` (и `XmlMappingLoader`, если заданы XML-маппинги). Пулы закрываются при `shutdown` приложения.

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

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/orm/tests
# или из корня
make test ARGS="--testsuite=Orm"
```
