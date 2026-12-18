# renesans/validation

Валидация объектов по PHP-атрибутам-ограничениям: встроенные констрейнты, группы, вложенная валидация, кастомные ограничения.

Пространство имён: `Renesans\Validation`.

## Установка

```bash
composer require renesans/validation
```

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
}

// Проверка одной группы (свойства без групп проверяются всегда)
$adminResult = $validator->validate($user, ['admin']);

try {
    $validator->validateOrThrow($user);
} catch (ValidationException $e) {
    $errors = $e->getErrors();
}
```

Ограничения пропускают `null` там, где это предусмотрено; нечисловые значения для `Range` дают нарушение, а `Length` для нестроковых значений игнорируется.

## Встроенные ограничения

Все атрибуты имеют `Attribute::TARGET_PROPERTY | IS_REPEATABLE` и реализуют [`ConstraintInterface`](src/ConstraintInterface.php) (`validate(mixed $value, string $path, ValidationContext $context): void`). Многие принимают `message` с плейсхолдерами `{{value}}`, `{{min}}`, `{{max}}`, `{{length}}`, `{{choices}}`, `{{pattern}}`, `{{format}}`.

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
| [`DateTime(format: 'Y-m-d H:i:s')`](src/Attribute/DateTime.php) | `DateTimeInterface` или строка точного формата |
| [`Count(min, max)`](src/Attribute/Count.php) | Количество элементов массива/`Countable` |
| [`Each(constraints)`](src/Attribute/Each.php) | Применяет скалярные ограничения к каждому элементу iterable |
| [`Valid`](src/Attribute/Valid.php) | Рекурсивно валидирует вложенный объект или объекты внутри iterable |
| [`Groups('a', 'b')`](src/Attribute/Groups.php) | Ограничивает свойства группой(ами) валидации |

## Валидатор

[`Validator`](src/Validator.php):

- `validate(object $object, ?array $groups = null): ValidationResult`;
- `validateOrThrow(object $object, ?array $groups = null): void` — бросает `ValidationException`;
- `validateValue(mixed $value, ConstraintInterface|array $constraints, string $path = '', ?array $groups = null): ValidationResult` — проверка произвольного значения без объекта (поддерживает `Valid` для вложенных объектов).

Конструктор принимает опциональный `Renesans\Reflection\ReflectionCache`. Ограничения можно вешать и на класс (атрибут, реализующий `ConstraintInterface`): он получит объект целиком и путь `''`.

[`ValidationResult`](src/ValidationResult.php): `isValid()`, `getViolations()`, `getErrors()` (группировка `propertyPath => list<string>`), `firstViolation()`, `count()`, `hasViolation(string $path)`.

[`Violation`](src/Violation.php) — `propertyPath`, `message`, `code`, `invalidValue`, `constraintClass` (и геттеры).

[`ValidationException`](src/ValidationException.php) — `getResult()`, `getViolations()`, `getErrors()`.

Путь нарушения строится через точку (`address.city`), для элементов iterable — индексами (`items[0].name`).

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
            $context->addViolation($path, $this->message ?? 'Value must be even.', 'even', $value, self::class);
        }
    }
}
```

`ValidationContext` хранит корневой объект (`getRoot()`), запрошенные группы (`getGroups()`, `isGroupActive(...)`) и нарушения валидации; `addViolation()` принимает путь, сообщение, код, невалидное значение и класс ограничения.

## Особенности и ограничения

- `Required` не проверяет неинициализированные типизированные свойства напрямую — геттер свойства возвращает `null`, что приводит к нарушению `Required`, а для необязательных свойств без значения — к пропуску (для типизированных свойств, не допускающих `null`, `null` может вызвать `TypeError` при доступе; инициализируйте свойства или используйте nullable-типы).
- `Groups`: если группы не переданы (или переданы пустые), проверяются все свойства; если группы заданы, свойство без `#[Groups]` проверяется всегда, свойство с группами — только при пересечении.
- `Each` не валидирует вложенные DTO: `Valid` внутри списка `Each` игнорируется — для коллекций объектов используйте `#[Valid]` на свойстве.
- Циклические ссылки при `Valid` защищены отслеживанием посещённых объектов в пределах ветки.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/validation/tests
# или из корня
make test ARGS="--testsuite=Validation"
```
