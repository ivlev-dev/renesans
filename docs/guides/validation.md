# Валидация DTO и значений

Пакет: [`renesans/validation`](https://github.com/ivlev-dev/renesans/blob/main/packages/validation/README.md). Пространство имён
`Renesans\Validation`. Валидация объектов по PHP-атрибутам с группами, вложенностью и кастомными
ограничениями.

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
    $errors = $result->getErrors(); // path => list<string>
    $first = $result->firstViolation();
}

$adminResult = $validator->validate($user, ['admin']);

try {
    $validator->validateOrThrow($user);
} catch (ValidationException $e) {
    $errors = $e->getErrors();
}
```

Свойства без `#[Groups]` проверяются всегда, свойства с группами — только при пересечении с
переданными группами (если группы не переданы — проверяются все).

## Встроенные ограничения

Все атрибуты — `Attribute::TARGET_PROPERTY | IS_REPEATABLE` и реализуют `ConstraintInterface`.
Сообщения поддерживают плейсхолдеры `{{value}}`, `{{min}}`, `{{max}}`, `{{length}}`, `{{choices}}`,
`{{pattern}}`, `{{format}}`.

| Атрибут | Поведение |
|---|---|
| `Required` | отклоняет только `null` |
| `NotBlank` | отклоняет `null`, пустую/пробельную строку, пустой массив |
| `Length(min, max)` | длина UTF-8 строки (нестроковые игнорируются) |
| `Range(min, max)` | число или numeric-строка в границах |
| `Positive(allowZero)` | число `> 0` (или `>= 0` при `allowZero: true`) |
| `Integer` / `Numeric` | `int`/целочисленный float/строка `^-?\d+$`; numeric-значение |
| `Boolean` | `bool`, `0`/`1`, `"0"`/`"1"`/`"true"`/`"false"` |
| `Email`, `Url`, `Uuid`, `Regex(pattern)` | фильтры и проверка шаблона/формата |
| `Choice(choices, strict)` | значение входит в список |
| `DateTime(format: 'Y-m-d H:i:s')` | `DateTimeInterface` или строка точного формата |
| `Count(min, max)` | количество элементов массива/`Countable` |
| `Each(constraints)` | применяет скалярные ограничения к элементам iterable |
| `Valid` | рекурсивно валидирует объект или объекты iterable |
| `Groups('a', 'b')` | ограничивает свойство группой валидации |

`Validator` также умеет `validateValue(mixed $value, ConstraintInterface|array $constraints, string $path = '', ?array $groups = null)`
для проверки произвольного значения без объекта. Ограничение-класс (атрибут на классе) получает
объект целиком и путь `''`.

`ValidationResult`: `isValid()`, `getViolations()`, `getErrors()`, `firstViolation()`, `count()`,
`hasViolation(string $path)`. `Violation` содержит `propertyPath`, `message`, `code`, `invalidValue`,
`constraintClass`. Путь вложенного объекта — через точку (`address.city`), элементов списка —
`items[0].name`.

## Своё ограничение

```php
<?php

declare(strict_types=1);

use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Even implements ConstraintInterface
{
    public function __construct(private ?string $message = null) {}

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }
        if (!is_int($value) || $value % 2 !== 0) {
            $context->addViolation($path, $this->message ?? 'Value must be even.', 'even', $value, self::class);
        }
    }
}
```

`ValidationContext` даёт корневой объект (`getRoot()`), группы (`getGroups()`,
`isGroupActive()`), нарушения и `addViolation(path, message, code, invalidValue, constraintClass)`.

## Ограничения

- `Required` не читает неинициализированные типизированные свойства напрямую: доступ к
  неинициализированному non-nullable свойству может дать `TypeError` — инициализируйте свойства
  или делайте их nullable.
- `Each` не валидирует вложенные DTO: `Valid` внутри `Each` игнорируется; для коллекций объектов
  используйте `#[Valid]` на свойстве-массиве.
- `Length` проверяет только строки, `Range` — числа/numeric-строки; остальные типы
  игнорируются/отклоняются согласно ограничению.
- Циклические ссылки при `Valid` отслеживаются в пределах ветки; очень глубокие структуры могут
  потреблять память.
- Нет встроенной локализации сообщений — переопределяйте `message` или переводите ошибки на уровне
  приложения.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/validation/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/validation
```

## Вложенная валидация, новые правила и БД

- **`Each` + `Valid`:** рекурсивно валидируют вложенные DTO и массивы объектов, пути ошибок
  вида `items[0].name`/`matrix[0][1].name`, с учётом групп и вложенных атрибутов.
- **Новые правила:** `Confirmed`, `Same`, `Different`, `RequiredIf` (сравнение sibling-полей
  относительно текущего пути), `Nullable` (маркер свойства: при `null` остальные ограничения
  пропускаются), `In`/`NotIn`, `Exists`/`Unique` (через `PresenceCheckerInterface` или
  callable; `Unique` поддерживает `ignoreColumn`/`ignoreValue`/`ignoreValueField`), файловые
  `File`, `Image`, `Mimes`, `MaxSize` (поддерживают `UploadedFileInterface`, локальные пути и
  `SplFileInfo`; размер в байтах/`K/KB/M/MB/G/GB/T/TB`). `MaxSize` **fail-closed**: если размер
  определить нельзя, добавляется нарушение.
- **`DatabasePresenceChecker`** (`Renesans\Validation\DatabasePresenceChecker`): `exists()` и
  `count()` поверх `Renesans\Database\ConnectionInterface` (либо второго аргумента-driver), SQL
  только с `?`-параметрами; идентификаторы валидируются `[A-Za-z_][A-Za-z0-9_]*` (можно
  `schema.table`) и экранируются по драйверу (PostgreSQL/SQLite `"..."`, MySQL `` `...` ``).
  `NULL`-значения правила пропускают, прямой `exists(..., null)` даёт `IS NULL`; ignore-условие
  применяется при непустых `ignoreColumn`/`ignoreValue`. Ошибки БД не превращаются в «валидно».
- **`ValidationFactory`**: собирает `Validator` и `DatabasePresenceChecker` из секции `validation`
  (`connection`, `driver`, `presence_checker`, `translator`, `reflection`, `serviceResolver`).

### Переводы сообщений

- `MessageTranslatorInterface`/`CallableMessageTranslator` (в пакете validation) и
  `ValidationTranslator` (в `renesans/translation`) — перевод ключей `validation.*` с
  параметрами (`field`, `value`, `min`, `max`, `length`, `choices`, `resource`, `column`, ...);
  без переводчика используются английские дефолты. Кастомные `message` не переводятся и
  сохраняют `{{...}}`-плейсхолдеры.
- `ValidationResult::errors()/toArray()` и `ValidationException::errors()/toArray()` возвращают
  `field => list<string>` — готово для `422` Problem Details в HTTP-слое.

### Ограничения

- Формат путей — `items[0].name` (не `items.0.name`), это существующий контракт пакета.
- `Confirmed`/`Same`/`Different`/`RequiredIf` используют строгое сравнение `===`.
- MIME-определение `Image`/`Mimes` опирается на `ext-fileinfo`; без него — менее надёжный
  fallback по расширению/клиентскому MIME.
- PostgreSQL/MySQL SQL проверен unit-тестами квотинга/параметров; реальный интеграционный прогон
  требует серверов (SQLite проверен).
