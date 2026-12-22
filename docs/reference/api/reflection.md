# Пакет `renesans/reflection`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Reflection`, `Renesans\Reflection\Exception`. Публичных типов: 11.

## `Renesans\Reflection\AttributeMetadata`

**final class** · namespace `Renesans\Reflection`

**Properties**

- `public readonly array $arguments`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, array $arguments = [])`
- `public static function fromArray(array $data, array $allowedClasses = []): Renesans\Reflection\AttributeMetadata`
- `public function getArgument(string|int $key, mixed $default = null): mixed`
- `public function instantiate(): object`
- `public function toArray(): array`

## `Renesans\Reflection\ClassMetadata`

**final class** · namespace `Renesans\Reflection`

**Properties**

- `public readonly ?Renesans\Reflection\MethodMetadata $constructor`
- `public readonly ?string $namespace`
- `public readonly ?string $parent`
- `public readonly array $attributes`
- `public readonly array $interfaces`
- `public readonly array $methods`
- `public readonly array $properties`
- `public readonly array $traits`
- `public readonly bool $isAbstract`
- `public readonly bool $isEnum`
- `public readonly bool $isFinal`
- `public readonly bool $isInstantiable`
- `public readonly bool $isInterface`
- `public readonly bool $isTrait`
- `public readonly string $name`
- `public readonly string $shortName`
- `public readonly string|false $fileName`

**Methods**

- `public function __construct(string $name, ?string $namespace, string $shortName, string|false $fileName, bool $isAbstract, bool $isFinal, bool $isInterface, bool $isTrait, bool $isEnum, bool $isInstantiable, ?string $parent = null, array $interfaces = [], array $traits = [], ?Renesans\Reflection\MethodMetadata $constructor = null, array $methods = [], array $properties = [], array $attributes = [])`
- `public static function fromArray(array $data, array $allowedClasses = []): Renesans\Reflection\ClassMetadata`
- `public function getAttribute(string $name): ?Renesans\Reflection\AttributeMetadata`
- `public function getAttributes(string $name): array`
- `public function getMethod(string $name): ?Renesans\Reflection\MethodMetadata`
- `public function getProperty(string $name): ?Renesans\Reflection\PropertyMetadata`
- `public function hasAttribute(string $name): bool`
- `public function toArray(): array`

## `Renesans\Reflection\Exception\ClassNotFoundException`

**final class** · namespace `Renesans\Reflection\Exception`

- Наследует: `Renesans\Reflection\Exception\MetadataException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Reflection\Exception\MemberNotFoundException`

**final class** · namespace `Renesans\Reflection\Exception`

- Наследует: `Renesans\Reflection\Exception\MetadataException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Reflection\Exception\MetadataException`

**class** · namespace `Renesans\Reflection\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Reflection\FunctionMetadata`

**final class** · namespace `Renesans\Reflection`

**Properties**

- `public readonly ?Renesans\Reflection\TypeMetadata $returnType`
- `public readonly ?string $namespace`
- `public readonly array $attributes`
- `public readonly array $parameters`
- `public readonly string $name`
- `public readonly string $shortName`

**Methods**

- `public function __construct(string $name, ?string $namespace, string $shortName, array $parameters = [], ?Renesans\Reflection\TypeMetadata $returnType = null, array $attributes = [])`
- `public static function fromArray(array $data, array $allowedClasses = []): Renesans\Reflection\FunctionMetadata`
- `public function toArray(): array`

## `Renesans\Reflection\MethodMetadata`

**final class** · namespace `Renesans\Reflection`

**Properties**

- `public readonly ?Renesans\Reflection\TypeMetadata $returnType`
- `public readonly array $attributes`
- `public readonly array $parameters`
- `public readonly bool $isAbstract`
- `public readonly bool $isConstructor`
- `public readonly bool $isFinal`
- `public readonly bool $isPrivate`
- `public readonly bool $isProtected`
- `public readonly bool $isPublic`
- `public readonly bool $isStatic`
- `public readonly bool $returnsReference`
- `public readonly string $declaringClass`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, string $declaringClass, bool $isPublic, bool $isProtected, bool $isPrivate, bool $isStatic, bool $isAbstract, bool $isFinal, array $parameters = [], ?Renesans\Reflection\TypeMetadata $returnType = null, array $attributes = [], bool $isConstructor = false, bool $returnsReference = false)`
- `public static function fromArray(array $data, array $allowedClasses = []): Renesans\Reflection\MethodMetadata`
- `public function toArray(): array`

## `Renesans\Reflection\ParameterMetadata`

**final class** · namespace `Renesans\Reflection`

**Properties**

- `public readonly ?Renesans\Reflection\TypeMetadata $type`
- `public readonly array $attributes`
- `public readonly bool $allowsNull`
- `public readonly bool $hasDefaultValue`
- `public readonly bool $isOptional`
- `public readonly bool $isPromoted`
- `public readonly bool $isVariadic`
- `public readonly int $position`
- `public readonly mixed $defaultValue`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, int $position, ?Renesans\Reflection\TypeMetadata $type, bool $allowsNull, bool $isOptional, bool $isVariadic, bool $isPromoted, bool $hasDefaultValue, mixed $defaultValue, array $attributes = [])`
- `public static function fromArray(array $data, array $allowedClasses = []): Renesans\Reflection\ParameterMetadata`
- `public function toArray(): array`

## `Renesans\Reflection\PropertyMetadata`

**final class** · namespace `Renesans\Reflection`

**Properties**

- `public readonly ?Renesans\Reflection\TypeMetadata $type`
- `public readonly array $attributes`
- `public readonly bool $hasDefaultValue`
- `public readonly bool $isPrivate`
- `public readonly bool $isPromoted`
- `public readonly bool $isProtected`
- `public readonly bool $isPublic`
- `public readonly bool $isReadonly`
- `public readonly bool $isStatic`
- `public readonly mixed $defaultValue`
- `public readonly string $declaringClass`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, string $declaringClass, bool $isPublic, bool $isProtected, bool $isPrivate, bool $isStatic, bool $isReadonly, bool $isPromoted, ?Renesans\Reflection\TypeMetadata $type = null, bool $hasDefaultValue = false, mixed $defaultValue = null, array $attributes = [])`
- `public static function fromArray(array $data, array $allowedClasses = []): Renesans\Reflection\PropertyMetadata`
- `public function toArray(): array`

## `Renesans\Reflection\ReflectionCache`

**final class** · namespace `Renesans\Reflection`

**Methods**

- `public function __construct(?string $cacheDir = null, array $allowedClasses = [])` — Creates a metadata cache. When $cacheDir is null only the in-memory cache is used. When a directory is given, class metadata is additionally persisted as serialized data files (never executed as PHP) and reused across instances and processes. The directory is created lazily with 0700 permissions and cache files are written with 0600 permissions; cache files owned by another user or writable by group/others are ignored. File-system failures (unwritable directory, failed atomic rename, corrupted cache file) never break metadata resolution: the cache silently degrades to in-memory storage, and corrupted entries are rebuilt from reflection. Writes are atomic (temporary file followed by rename).
- `public function class(string $class): Renesans\Reflection\ClassMetadata`
- `public function clear(): void`
- `public function function(string $function): Renesans\Reflection\FunctionMetadata`
- `public function getCacheDir(): ?string`
- `public function getMemoryCount(): int`
- `public function hasClass(string $class): bool`
- `public function method(string $class, string $method): Renesans\Reflection\MethodMetadata`
- `public function property(string $class, string $property): Renesans\Reflection\PropertyMetadata`
- `public function warmUp(iterable $classes): void`

## `Renesans\Reflection\TypeMetadata`

**final class** · namespace `Renesans\Reflection`

**Properties**

- `public readonly ?string $name`
- `public readonly array $members`
- `public readonly bool $allowsNull`
- `public readonly bool $isBuiltin`
- `public readonly string $kind`

**Methods**

- `public function __construct(string $kind, ?string $name, bool $isBuiltin, bool $allowsNull, array $members = [])`
- `public static function fromArray(array $data): Renesans\Reflection\TypeMetadata`
- `public function getClassNames(): array`
- `public function getName(): ?string`
- `public function isClass(): bool`
- `public function toArray(): array`

