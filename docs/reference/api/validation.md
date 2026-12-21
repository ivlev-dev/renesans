# Пакет `renesans/validation`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Validation`, `Renesans\Validation\Attribute`. Публичных типов: 41.

## `Renesans\Validation\Attribute\Boolean`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Choice`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly array $choices`
- `public readonly bool $strict`

**Methods**

- `public function __construct(array $choices, ?string $message = null, bool $strict = true)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Confirmed`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Count`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?int $max`
- `public readonly ?string $message`
- `public readonly int $min`

**Methods**

- `public function __construct(int $min = 0, ?int $max = null, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\DateTime`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly string $format`

**Methods**

- `public function __construct(string $format = 'Y-m-d H:i:s', ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Different`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly string $field`

**Methods**

- `public function __construct(string $field, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Each`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly array $constraints`

**Methods**

- `public function __construct(array $constraints, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Email`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Exists`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly string $column`
- `public readonly string $resource`

**Methods**

- `public function __construct(string $resource, string $column, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\File`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Groups`

**final readonly class** · namespace `Renesans\Validation\Attribute`

**Properties**

- `public readonly array $groups`

**Methods**

- `public function __construct(string ...$groups)`

## `Renesans\Validation\Attribute\Image`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\In`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly array $choices`
- `public readonly bool $strict`

**Methods**

- `public function __construct(array $choices, ?string $message = null, bool $strict = true)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Integer`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Length`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?int $max`
- `public readonly ?int $min`
- `public readonly ?string $message`

**Methods**

- `public function __construct(?int $min = null, ?int $max = null, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\MaxSize`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly string|int $maxSize`

**Methods**

- `public function __construct(string|int $maxSize, ?string $message = null)`
- `public function maxBytes(): int`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Mimes`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(array|string $mimes, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\NotBlank`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\NotIn`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly array $choices`
- `public readonly bool $strict`

**Methods**

- `public function __construct(array $choices, ?string $message = null, bool $strict = true)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Nullable`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Methods**

- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Numeric`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Positive`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly bool $allowZero`

**Methods**

- `public function __construct(?string $message = null, bool $allowZero = false)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Range`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly int|float|null $max`
- `public readonly int|float|null $min`

**Methods**

- `public function __construct(int|float|null $min = null, int|float|null $max = null, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Regex`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly string $pattern`

**Methods**

- `public function __construct(string $pattern, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Required`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\RequiredIf`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly mixed $value`
- `public readonly string $field`

**Methods**

- `public function __construct(string $field, mixed $value = true, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Same`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`
- `public readonly string $field`

**Methods**

- `public function __construct(string $field, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Unique`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $ignoreColumn`
- `public readonly ?string $ignoreValueField`
- `public readonly ?string $message`
- `public readonly mixed $ignoreValue`
- `public readonly string $column`
- `public readonly string $resource`

**Methods**

- `public function __construct(string $resource, string $column, ?string $ignoreColumn = null, mixed $ignoreValue = null, ?string $ignoreValueField = null, ?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Url`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Uuid`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Properties**

- `public readonly ?string $message`

**Methods**

- `public function __construct(?string $message = null)`
- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\Attribute\Valid`

**final readonly class** · namespace `Renesans\Validation\Attribute`

- Реализует: `Renesans\Validation\ConstraintInterface`

**Methods**

- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\ConstraintInterface`

**interface** · namespace `Renesans\Validation`

**Methods**

- `public function validate(mixed $value, string $path, Renesans\Validation\ValidationContext $context): void`

## `Renesans\Validation\DatabasePresenceChecker`

**final class** · namespace `Renesans\Validation`

Presence checker backed by a Renesans database connection. Table and column identifiers are validated against a strict ASCII identifier grammar and quoted for the connection driver; lookup values are always passed as bound parameters. Database errors are never converted into a "not found" result: connection/query exceptions propagate to the caller (fail-closed). Semantics: - \`exists(..., null)\` checks \`column IS NULL\` (direct calls only; \`Exists\` and \`Unique\` constraints skip \`null\` values before calling the checker, so nullable fields are not treated as duplicates through the Validator). - The ignore clause (\`ignoreColumn\` / \`ignoreValue\`) is applied only when both are non-null. It translates to \`ignoreColumn &lt;&gt; ?\` and therefore does not exclude rows whose \`ignoreColumn\` is NULL.

- Реализует: `Renesans\Validation\PresenceCheckerInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, ?string $driver = null)`
- `public function count(string $resource, string $column, mixed $value, ?string $ignoreColumn = null, mixed $ignoreValue = null): int` — Counts matching rows, optionally excluding the current record. Not part of PresenceCheckerInterface (which only declares exists()), but useful for checks that need the number of conflicting records.
- `public function driver(): string`
- `public function exists(string $resource, string $column, mixed $value, ?string $ignoreColumn = null, mixed $ignoreValue = null): bool`

## `Renesans\Validation\MessageTranslatorInterface`

**interface** · namespace `Renesans\Validation`

**Methods**

- `public function translate(string $key, array $replace = []): ?string` — Translate a validation message key. Returns null when the key is not available in the catalog.

## `Renesans\Validation\PresenceCheckerInterface`

**interface** · namespace `Renesans\Validation`

**Methods**

- `public function exists(string $resource, string $column, mixed $value, ?string $ignoreColumn = null, mixed $ignoreValue = null): bool` — Check whether a record with the given column value exists in a resource.

## `Renesans\Validation\ValidationContext`

**final class** · namespace `Renesans\Validation`

**Methods**

- `public function __construct(mixed $root, ?array $groups = null)`
- `public function addViolation(string $path, string $message, string $code, mixed $invalidValue = null, ?string $constraintClass = null): void`
- `public function getGroups(): ?array`
- `public function getMessageTranslator(): ?Renesans\Validation\MessageTranslatorInterface`
- `public function getPresenceChecker(): ?Renesans\Validation\PresenceCheckerInterface`
- `public function getRoot(): mixed`
- `public function getViolations(): array`
- `public function isGroupActive(string ...$groups): bool`
- `public function message(string $key, ?string $custom, string $default, array $params, string $path): string` — Formats a violation message, using a custom message verbatim or consulting the configured translator under the "validation.&lt;key&gt;" namespace.
- `public function resolvePath(string $path): array` — Resolves a root-relative path (dot and bracket notation) to a value.
- `public function resolveSiblingValue(string $currentPath, string $field): array` — Resolves a sibling field relative to the parent path of the current property.
- `public function setMessageTranslator(?Renesans\Validation\MessageTranslatorInterface $translator): void`
- `public function setNestedValidator(?Closure $validator): void`
- `public function setPathResolver(?Closure $resolver): void`
- `public function setPresenceChecker(?Renesans\Validation\PresenceCheckerInterface $checker): void`
- `public function validateNested(mixed $value, string $path): void` — Validates a nested DTO or iterable of DTOs using the validator that owns this context.

## `Renesans\Validation\ValidationException`

**final class** · namespace `Renesans\Validation`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(Renesans\Validation\ValidationResult $result, string $message = '')`
- `public function errors(): array`
- `public function getErrors(): array`
- `public function getResult(): Renesans\Validation\ValidationResult`
- `public function getViolations(): array`
- `public function toArray(): array` — Structured field =&gt; messages map suitable for an HTTP 422 JSON body.

## `Renesans\Validation\ValidationFactory`

**final class** · namespace `Renesans\Validation`

Builds a Validator (and its presence checker) from a \`validation\` configuration section. Supported keys: - \`presence\_checker\`: PresenceCheckerInterface, callable, service id or null - \`connection\`: ConnectionInterface, service id or null (used to build DatabasePresenceChecker) - \`driver\`: optional driver override for DatabasePresenceChecker (pgsql/mysql/sqlite aliases) - \`translator\`: MessageTranslatorInterface, callable, service id or null - \`reflection\`: ReflectionCache, service id or null A service resolver (for example \`$app-&gt;getContainer()-&gt;get(...)\`) is required only when string service ids are used. Explicit arguments passed to createValidator() override config.

**Methods**

- `public function __construct(array $config = [], ?callable $serviceResolver = null)`
- `public function createDatabasePresenceChecker(): ?Renesans\Validation\DatabasePresenceChecker` — Builds DatabasePresenceChecker from the \`connection\` and \`driver\` config keys. Returns null when no connection is configured.
- `public function createPresenceChecker(): ?Renesans\Validation\PresenceCheckerInterface`
- `public function createValidator(?Renesans\Reflection\ReflectionCache $reflection = null, Renesans\Validation\MessageTranslatorInterface|callable|null $translator = null, Renesans\Validation\PresenceCheckerInterface|callable|null $presenceChecker = null): Renesans\Validation\Validator` — Explicit non-null arguments take precedence over configuration values.
- `public static function fromConfig(array $config, ?callable $serviceResolver = null): Renesans\Validation\ValidationFactory`

## `Renesans\Validation\ValidationResult`

**final class** · namespace `Renesans\Validation`

**Methods**

- `public function __construct(array $violations = [])`
- `public function count(): int`
- `public function errors(): array` — Alias for getErrors(), convenient for JSON error responses.
- `public function firstViolation(): ?Renesans\Validation\Violation`
- `public function getErrors(): array`
- `public function getViolations(): array`
- `public function hasViolation(string $path): bool`
- `public function isValid(): bool`
- `public function toArray(): array` — Structured field =&gt; messages map suitable for an HTTP 422 JSON body.

## `Renesans\Validation\Validator`

**final class** · namespace `Renesans\Validation`

**Methods**

- `public function __construct(?Renesans\Reflection\ReflectionCache $reflection = null, Renesans\Validation\MessageTranslatorInterface|callable|null $translator = null, Renesans\Validation\PresenceCheckerInterface|callable|null $presenceChecker = null)`
- `public function validate(object $object, ?array $groups = null): Renesans\Validation\ValidationResult`
- `public function validateOrThrow(object $object, ?array $groups = null): void`
- `public function validateValue(mixed $value, Renesans\Validation\ConstraintInterface|array $constraints, string $path = '', ?array $groups = null): Renesans\Validation\ValidationResult`

## `Renesans\Validation\Violation`

**final readonly class** · namespace `Renesans\Validation`

**Properties**

- `public readonly ?string $constraintClass`
- `public readonly mixed $invalidValue`
- `public readonly string $code`
- `public readonly string $message`
- `public readonly string $propertyPath`

**Methods**

- `public function __construct(string $propertyPath, string $message, string $code, mixed $invalidValue = null, ?string $constraintClass = null)`
- `public function getCode(): string`
- `public function getConstraintClass(): ?string`
- `public function getInvalidValue(): mixed`
- `public function getMessage(): string`
- `public function getPropertyPath(): string`

