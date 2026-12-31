# renesans/validation

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Валидация объектов по PHP-атрибутам-ограничениям: встроенные констрейнты, группы, вложенная валидация, файловые и DB-правила, локализация сообщений, кастомные ограничения.

Пространство имён: `Renesans\Validation`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/validation":"0.1.0","renesans/translation":"0.1.0","renesans/database":"0.1.0"}}}'
composer require renesans/validation:^0.1.0

# опционально: перевод сообщений валидации через renesans/translation
composer require renesans/translation:^0.1.0

# опционально: DatabasePresenceChecker для правил Exists/Unique через БД
composer require renesans/database:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Groups;
use Renesans\Validation\Attribute\Length;
use Renesans\Validation\Attribute\Range;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\Valid;
use Renesans\Validation\ValidationException;
use Renesans\Validation\Validator;

final class Address
{
    #[Required]
    public string $city = '';

    #[Required]
    #[Length(min: 5, max: 10)]
    public string $postalCode = '';
}

final class User
{
    #[Required]
    #[Length(min: 2, max: 50)]
    public string $name = '';

    #[Required]
    #[Email]
    public string $email = '';

    #[Range(min: 18, max: 120)]
    public int $age = 18;

    #[Valid]
    public ?Address $address = null;

    #[Groups('admin')]
    #[Required]
    public ?string $role = null;
}

$validator = new Validator();

$user = new User();
$user->name = 'Alice';
$user->email = 'alice@example.com';

$result = $validator->validate($user);
if (!$result->isValid()) {
    $first = $result->firstViolation();
    $errors = $result->getErrors(); // path => list<string>
    $payload = $result->toArray();  // то же, удобно для JSON-ответа
}

// Проверка одной группы (свойства без групп проверяются всегда)
$adminResult = $validator->validate($user, ['admin']);

try {
    $validator->validateOrThrow($user);
} catch (ValidationException $e) {
    $errors = $e->getErrors();
    $jsonErrors = $e->errors(); // или $e->toArray()
}
```

Ограничения пропускают `null` там, где это предусмотрено; нечисловые значения для `Range` дают нарушение, а `Length` для нестроковых значений игнорируется.

## Встроенные ограничения

Все атрибуты имеют `Attribute::TARGET_PROPERTY | IS_REPEATABLE` и реализуют [`ConstraintInterface`](src/ConstraintInterface.php) (`validate(mixed $value, string $path, ValidationContext $context): void`). Многие принимают `message` с плейсхолдерами `{{value}}`, `{{min}}`, `{{max}}`, `{{length}}`, `{{choices}}`, `{{pattern}}`, `{{format}}`, `{{mimes}}` и т.д.

| Атрибут | Поведение |
|---------|-----------|
| [`Required`](src/Attribute/Required.php) | Отклоняет только `null` |
| [`NotBlank`](src/Attribute/NotBlank.php) | Отклоняет `null`, пустую/пробельную строку, пустой массив |
| [`Length(min, max, message)`](src/Attribute/Length.php) | Длина строки в UTF-8 символах (проверяется только для строк) |
| [`Range(min, max, message)`](src/Attribute/Range.php) | Число или numeric-строка в границах (`int|float|null`) |
| [`Positive(message, allowZero)`](src/Attribute/Positive.php) | Число > 0 или >= 0 при `allowZero: true` |
| [`Integer`](src/Attribute/Integer.php) | `int`, целочисленный float или строка `^-?\d+$` |
| [`Numeric`](src/Attribute/Numeric.php) | `int`, `float` или numeric-строка |
| [`Boolean`](src/Attribute/Boolean.php) | `bool`, `0`/`1`, `"0"`/`"1"`/`"true"`/`"false"` |
| [`Email`](src/Attribute/Email.php) | `filter_var(..., FILTER_VALIDATE_EMAIL)` |
| [`Url`](src/Attribute/Url.php) | `FILTER_VALIDATE_URL` |
| [`Regex(pattern)`](src/Attribute/Regex.php) | Проверка регулярного выражения; невалидный паттерн отклоняется в конструкторе |
| [`Uuid`](src/Attribute/Uuid.php) | UUID версий 1–8 |
| [`Choice(choices, strict: true)`](src/Attribute/Choice.php) | Значение входит в список; `strict` — строгое сравнение |
| [`In(choices, strict: true)`](src/Attribute/In.php) | Значение входит в разрешённый список |
| [`NotIn(choices, strict: true)`](src/Attribute/NotIn.php) | Значение не входит в запрещённый список |
| [`DateTime(format: 'Y-m-d H:i:s')`](src/Attribute/DateTime.php) | `DateTimeInterface` или строка точного формата |
| [`Count(min, max)`](src/Attribute/Count.php) | Количество элементов массива/`Countable` |
| [`Each(constraints)`](src/Attribute/Each.php) | Применяет ограничения к каждому элементу iterable; поддерживает `Valid` для вложенных DTO |
| [`Valid`](src/Attribute/Valid.php) | Рекурсивно валидирует вложенный объект или объекты внутри iterable (включая вложенные списки) |
| [`Nullable`](src/Attribute/Nullable.php) | Маркер свойства: при `null` остальные ограничения свойства пропускаются |
| [`RequiredIf(field, value: true)`](src/Attribute/RequiredIf.php) | Требует не `null`, если sibling-поле равно `value` (строго) |
| [`Confirmed`](src/Attribute/Confirmed.php) | Значение должно совпадать с `<field>_confirmation` (строго) |
| [`Same(field)`](src/Attribute/Same.php) | Значение должно совпадать со значением sibling-поля |
| [`Different(field)`](src/Attribute/Different.php) | Значение должно отличаться от значения sibling-поля |
| [`Exists(resource, column)`](src/Attribute/Exists.php) | Значение должно существовать в источнике (через `PresenceCheckerInterface`) |
| [`Unique(resource, column, ignoreColumn, ignoreValue, ignoreValueField)`](src/Attribute/Unique.php) | Значение должно быть уникальным в источнике; можно исключить текущую запись |
| [`File`](src/Attribute/File.php) | Валидный загруженный файл (`UploadedFileInterface`) или существующий читаемый локальный файл |
| [`Image`](src/Attribute/Image.php) | Валидный файл с MIME `image/*` (определение через `finfo`/расширение) |
| [`Mimes(mimes)`](src/Attribute/Mimes.php) | Расширения (`jpg`, `pdf`) или MIME-типы (`image/png`, `image/*`) |
| [`MaxSize(maxSize)`](src/Attribute/MaxSize.php) | Максимальный размер файла в байтах или строках `1K`, `2M`, `1.5GB` |
| [`Groups('a', 'b')`](src/Attribute/Groups.php) | Ограничивает свойства группой(ами) валидации |

### Вложенные DTO, `Valid` и `Each`

`Valid` рекурсивно обходит объекты и вложенные массивы/iterable с объектами, сохраняя путь, группы и вложенные атрибуты. `Each` применяет скалярные ограничения к каждому элементу и, если в списке передан `new Valid()`, рекурсивно валидирует вложенные DTO/массивы.

```php
use Renesans\Validation\Attribute\Each;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Valid;

final class OrderLine
{
    public function __construct(
        #[NotBlank]
        public string $sku = '',
    ) {}
}

final class Order
{
    /**
     * @param list<OrderLine> $lines
     * @param list<list<OrderLine>> $matrix
     */
    public function __construct(
        #[Each([new NotBlank(), new Valid()])]
        public array $lines = [],
        #[Each([new Valid()])]
        public array $matrix = [],
    ) {}
}
```

Пути нарушений: `lines[1].sku`, для вложенных списков — `matrix[0][1].sku`. Группы (`#[Groups('create')]`) внутри вложенных объектов учитываются так же, как на верхнем уровне.

### Сравнение и условные правила

```php
use Renesans\Validation\Attribute\Confirmed;
use Renesans\Validation\Attribute\Different;
use Renesans\Validation\Attribute\Nullable;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\RequiredIf;
use Renesans\Validation\Attribute\Same;

final class ChangePasswordDto
{
    public function __construct(
        public string $role = 'user',
        #[RequiredIf('role', 'admin')]
        public ?string $token = null,
        #[Confirmed]
        public ?string $password = null,
        public ?string $password_confirmation = null,
        #[Same('password')]
        public ?string $repeat = null,
        #[Different('password')]
        public ?string $newPassword = null,
        #[Nullable]
        #[Required]
        public ?string $optionalNote = null,
    ) {}
}
```

Поля `Confirmed`, `Same`, `Different`, `RequiredIf` ищутся относительно родителя свойства (для `profile.password` — `profile.password_confirmation` / `profile.<field>`); можно указать и путь от корня с точками/индексами. Сравнения строгие (`===`), `null` в проверяемом значении пропускается.

### `Exists` / `Unique` без зависимости от БД

Правила работают через абстракцию [`PresenceCheckerInterface`](src/PresenceCheckerInterface.php) или callable, переданный в `Validator`:

```php
use Renesans\Validation\PresenceCheckerInterface;
use Renesans\Validation\Validator;

$checker = new class implements PresenceCheckerInterface {
    public function exists(
        string $resource,
        string $column,
        mixed $value,
        ?string $ignoreColumn = null,
        mixed $ignoreValue = null,
    ): bool {
        // Например, PDO-запрос с плейсхолдерами; имена table/column — из кода (атрибутов)
        // return $pdo->query(...)->fetchColumn() !== false;
        return $resource === 'users' && $column === 'email' && $value === 'taken@example.com';
    }
};

$validator = new Validator(presenceChecker: $checker);
// или callable:
$validator = new Validator(presenceChecker: static function (string $resource, string $column, mixed $value, ?string $ignoreColumn = null, mixed $ignoreValue = null): bool {
    return false;
});
```

Использование в DTO:

```php
use Renesans\Validation\Attribute\Exists;
use Renesans\Validation\Attribute\Unique;

final class UserDto
{
    public function __construct(
        public ?int $id = null,
        #[Exists('users', 'email')]
        public ?string $email = null,
        #[Unique('users', 'email', ignoreColumn: 'id', ignoreValueField: 'id')]
        public ?string $username = null,
    ) {}
}
```

Если для `Exists`/`Unique` не настроен presence checker, валидация бросает `LogicException`. `Unique` поддерживает исключение текущей записи: статическим `ignoreValue` или значением sibling-поля `ignoreValueField`.

### `Exists` / `Unique` через базу данных

Для production-использования с `Renesans\Database\ConnectionInterface` (в том числе `ConnectionPool` и драйверами `database-postgres`, `database-mysql`, `database-sqlite`) есть готовый [`DatabasePresenceChecker`](src/DatabasePresenceChecker.php):

```php
use Renesans\Database\ConnectionInterface;
use Renesans\Validation\Attribute\Exists;
use Renesans\Validation\Attribute\Unique;
use Renesans\Validation\DatabasePresenceChecker;
use Renesans\Validation\Validator;

/** @var ConnectionInterface $connection */
$checker = new DatabasePresenceChecker($connection);
$validator = new Validator(presenceChecker: $checker);

final class UserDto
{
    public function __construct(
        public ?int $id = null,
        #[Exists('users', 'email')]
        public ?string $email = null,
        #[Unique('users', 'email', ignoreColumn: 'id', ignoreValueField: 'id')]
        public ?string $newEmail = null,
    ) {}
}
```

Что генерируется:

- `exists()` — `SELECT 1 FROM <table> WHERE <column> = ? LIMIT 1` с `$value` в параметрах; при `ignoreColumn` и не-`null` `ignoreValue` добавляется `AND <ignoreColumn> <> ?`.
- `count()` (дополнительный метод сверх [`PresenceCheckerInterface`](src/PresenceCheckerInterface.php), который объявляет только `exists()`) — `SELECT COUNT(*) ...` с той же ignore-семантикой и возвращает `int`.
- Драйвер берётся из `$connection->getDriverName()` и нормализуется: `postgres`/`postgresql`/`pgsql` → двойные кавычки, `mysql`/`mariadb` → обратные кавычки, `sqlite`/`sqlite3` → двойные кавычки. Неизвестный драйвер отклоняется `InvalidArgumentException`; драйвер можно переопределить вторым аргументом `new DatabasePresenceChecker($connection, 'mysql')`.
- Идентификаторы таблицы, колонки и `ignoreColumn` валидируются строго: каждый сегмент (допускается `schema.table` через точку) должен соответствовать `[A-Za-z_][A-Za-z0-9_]*`; произвольный SQL, кавычки, пробелы, комментарии и инъекции отклоняются `InvalidArgumentException` до запроса.
- Значения не интерполируются в SQL: допускаются `int|float|string|bool|null` (дробные `NAN`/`INF` и массивы/объекты отклоняются `InvalidArgumentException`), всё передаётся через параметры `?`.

Семантика `NULL` и `ignore`:

- Правила `Exists`/`Unique` пропускают `null` до вызова checker-а, поэтому nullable-поля с `null` не считаются ни обязательными, ни дублями (как и в SQL `UNIQUE`, где несколько `NULL` допустимы).
- Прямой вызов `$checker->exists($table, $column, null)` проверяет `column IS NULL` (без параметров) — это корректная проверка существования `NULL`, а не `column = NULL`.
- Ignore-условие применяется только когда заданы оба значения `ignoreColumn` и `ignoreValue` (не `null`). `ignoreValue === null` (например, ещё не сохранённая запись с `id = null`) означает «исключать нечего». Строки, у которых `ignoreColumn` равен `NULL`, условием `<> ?` не исключаются.

Ошибки: ошибки подключения/запроса (`DatabaseException`, `QueryException` и т.п.) не перехватываются и не превращаются в «запись не найдена» или «валидация прошла» — они пробрасываются вызывающему коду (fail-closed). `InvalidArgumentException` бросается только на некорректные входные данные (идентификаторы, тип значения, неподдерживаемый драйвер).

### Фабрика `ValidationFactory`

[`ValidationFactory`](src/ValidationFactory.php) собирает `Validator` и `DatabasePresenceChecker` из секции конфигурации `validation` без зависимости от `renesans/application`:

```php
use Renesans\Validation\ValidationFactory;

$factory = new ValidationFactory(
    config: [
        // ConnectionInterface или id сервиса (нужен service resolver)
        'connection' => $connection,
        // опционально: переопределить драйвер DatabasePresenceChecker
        'driver' => null,
        // PresenceCheckerInterface | callable | id сервиса; приоритетнее connection
        'presence_checker' => null,
        // MessageTranslatorInterface | callable | id сервиса
        'translator' => null,
        // ReflectionCache | id сервиса
        'reflection' => null,
    ],
    // callable(string $id): mixed — например, fn (string $id) => $container->get($id)
    serviceResolver: null,
);

$validator = $factory->createValidator();
$presenceChecker = $factory->createPresenceChecker(); // PresenceCheckerInterface|null
$databaseChecker = $factory->createDatabasePresenceChecker(); // DatabasePresenceChecker|null
```

Явные (не `null`) аргументы `createValidator($reflection, $translator, $presenceChecker)` перекрывают значения из конфигурации. При регистрации в контейнере приложения фабрику удобно вызвать в провайдере:

```php
$container->singleton(Validator::class, static function () use ($app): Validator {
    $section = $app->getConfig()->get('validation');

    return (new ValidationFactory(
        is_array($section) ? $section : [],
        static fn (string $id): mixed => $app->getContainer()->get($id),
    ))->createValidator();
});
```

Для `validation.connection`, `validation.presence_checker`, `validation.translator` и `validation.reflection` строковые значения трактуются как id сервисов и требуют `serviceResolver`; без него или при неверном типе сервиса/конфигурации бросается `InvalidArgumentException`.

### Файловые правила

`File`, `Image`, `Mimes`, `MaxSize` принимают:
- `Psr\Http\Message\UploadedFileInterface` (например, `Renesans\Http\Message\UploadedFile`);
- строку — путь к существующему читаемому локальному файлу;
- `SplFileInfo`.

```php
use Renesans\Validation\Attribute\File;
use Renesans\Validation\Attribute\Image;
use Renesans\Validation\Attribute\MaxSize;
use Renesans\Validation\Attribute\Mimes;

final class UploadDto
{
    #[File]
    #[MaxSize('2M')]
    #[Mimes(['pdf', 'jpg', 'png'])]
    public mixed $document = null;

    #[Image]
    #[MaxSize(512 * 1024)]
    public mixed $avatar = null;
}
```

MIME определяется через `finfo` по содержимому; если расширение `fileinfo` недоступно или поток не читается, используется сопоставление расширения/клиентского MIME. Размер для `MaxSize` — байты или `K`/`KB`/`M`/`MB`/`G`/`GB`/`T`/`TB`. При ошибке загрузки (`UPLOAD_ERR_*`) файл считается невалидным. Если размер файла определить невозможно (`getSize() === null` и поток недоступен/без размера), `MaxSize` отклоняет значение (fail-closed) с сообщением `The file size could not be determined.`.

### Локализация сообщений

По умолчанию сообщения — английские. Можно передать в `Validator` реализацию [`MessageTranslatorInterface`](src/MessageTranslatorInterface.php) или callable `function (string $key, array $replace): ?string`. Ключи передаются с префиксом `validation.` (`validation.required`, `validation.email`, `validation.length`, `validation.unique`, ...). Если переводчик вернул `null` или тот же ключ — используется английский дефолт.

```php
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Translator;
use Renesans\Translation\ValidationTranslator;
use Renesans\Validation\Validator;

$translator = new Translator(new ArrayCatalog([
    'ru' => [
        'validation' => [
            'required' => 'Поле :field обязательно.',
            'email' => 'Поле :field содержит некорректный email: :value.',
            'length' => 'Поле :field: длина от :min до :max (сейчас :length).',
            'unique' => 'Поле :field уже занято в :resource.:column.',
        ],
    ],
]), 'ru', 'en');

$validator = new Validator(
    translator: new ValidationTranslator($translator),
);

// Кастомный переводчик:
$validator = new Validator(translator: static function (string $key, array $replace): ?string {
    if ($key === 'validation.required') {
        return 'Нужно поле {{field}}';
    }
    return null;
});
```

В каталогах перевода используются плейсхолдеры `:name` / `{name}` (их подставляет `Translator`). Параметр `field` — путь свойства, дополнительно передаются `value`, `min`, `max`, `length`, `count`, `choices`, `pattern`, `format`, `allowZero`, `resource`, `column`, `confirmedField`, `otherField`, `otherValue`, `maxSize`, `maxBytes`, `size`, `filename`, `mimes` (нескалярные/булевы значения для переводчика приводятся к строке). Кастомный `message` в атрибуте не переводится и поддерживает `{{...}}`.

| Ключ (`validation.<key>`) | Где используется |
|---------------------------|-------------------|
| `required`, `not_blank`, `length`, `range`, `positive`, `integer`, `numeric`, `boolean`, `email`, `url`, `regex`, `uuid`, `datetime`, `choice`, `count`, `each` | Базовые ограничения |
| `in`, `not_in`, `required_if`, `confirmed`, `same`, `different` | Сравнение/выбор |
| `exists`, `unique` | DB-правила |
| `file`, `image`, `mimes`, `max_size` | Файловые правила |

## Валидатор

[`Validator`](src/Validator.php):

- `new Validator(?ReflectionCache $reflection = null, MessageTranslatorInterface|callable|null $translator = null, PresenceCheckerInterface|callable|null $presenceChecker = null)`;
- `validate(object $object, ?array $groups = null): ValidationResult`;
- `validateOrThrow(object $object, ?array $groups = null): void` — бросает `ValidationException`;
- `validateValue(mixed $value, ConstraintInterface|array $constraints, string $path = '', ?array $groups = null): ValidationResult` — проверка произвольного значения без объекта (поддерживает `Valid` для вложенных объектов/массивов).

Ограничения можно вешать и на класс (атрибут, реализующий `ConstraintInterface`): он получит объект целиком и путь `''`.

[`ValidationResult`](src/ValidationResult.php): `isValid()`, `getViolations()`, `getErrors()` (группировка `propertyPath => list<string>`), `errors()` и `toArray()` (алиасы для JSON), `firstViolation()`, `count()`, `hasViolation(string $path)`.

[`Violation`](src/Violation.php) — `propertyPath`, `message`, `code`, `invalidValue`, `constraintClass` (и геттеры).

[`ValidationException`](src/ValidationException.php) — `getResult()`, `getViolations()`, `getErrors()`, `errors()`, `toArray()`. Для HTTP 422 удобно:

```php
} catch (ValidationException $e) {
    return new JsonResponse(['errors' => $e->toArray()], 422);
}
```

Путь нарушения строится через точку (`address.city`), для элементов iterable — индексами (`items[0].name`, `matrix[0][1].name`).

## Кастомное ограничение

```php
<?php

declare(strict_types=1);

use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Even implements ConstraintInterface
{
    public function __construct(private ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (!is_int($value) || $value % 2 !== 0) {
            $message = $context->message(
                'even',
                $this->message,
                'Value must be even.',
                ['value' => $value],
                $path,
            );
            $context->addViolation($path, $message, 'even', $value, self::class);
        }
    }
}
```

`ValidationContext` хранит корневой объект (`getRoot()`), запрошенные группы (`getGroups()`, `isGroupActive(...)`), переводчик (`getMessageTranslator()`), presence checker (`getPresenceChecker()`), умеет форматировать/переводить сообщения (`message(...)`), разрешать путь (`resolvePath()`, `resolveSiblingValue()`) и рекурсивно валидировать вложенные значения (`validateNested()`); `addViolation()` принимает путь, сообщение, код, невалидное значение и класс ограничения.

## Особенности и ограничения

- `Required` не проверяет неинициализированные типизированные свойства напрямую — геттер свойства возвращает `null`, что приводит к нарушению `Required`, а для необязательных свойств без значения — к пропуску (инициализируйте свойства или используйте nullable-типы).
- `Groups`: если группы не переданы (или переданы пустые), проверяются все свойства; если группы заданы, свойство без `#[Groups]` проверяется всегда, свойство с группами — только при пересечении.
- `Valid` и `Each([..., new Valid()])` рекурсивно проверяют вложенные объекты и массивы объектов; циклические ссылки при `Valid` защищены отслеживанием посещённых объектов в пределах ветки.
- `Nullable` — маркер свойства: при `null` пропускаются все ограничения этого свойства, включая `Required`/`NotBlank`. Для `validateValue()` используйте явную логику.
- `File`/`Image`/`Mimes`/`MaxSize` опираются на `psr/http-message` (для `UploadedFileInterface`) и `ext-fileinfo` для надёжного определения MIME; без `fileinfo` возможна проверка по расширению.
- `MaxSize` работает fail-closed: если размер файла неизвестен, значение отклоняется.
- Для `Exists`/`Unique` без настроенного checker-а бросается `LogicException`.
- `DatabasePresenceChecker` требует `renesans/database` (`ConnectionInterface`) и поддерживает только драйверы PostgreSQL, MySQL/MariaDB и SQLite; идентификаторы — только ASCII-буквы/цифры/`_` (сегменты через `.`).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/validation/tests
# или из корня
make test ARGS="--testsuite=Validation"
```
