# Пакет `renesans/features`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Features`, `Renesans\Features\Audit`, `Renesans\Features\Store`. Публичных типов: 17.

## `Renesans\Features\ArrayFeatureStore`

**final class** · namespace `Renesans\Features`

- Реализует: `Renesans\Features\FeatureStoreInterface`

**Methods**

- `public function __construct(array $definitions = [])`
- `public function all(): array`
- `public function delete(string $name): void`
- `public function get(string $name): ?Renesans\Features\FeatureFlag`
- `public function set(Renesans\Features\FeatureFlag $flag): void`

## `Renesans\Features\Audit\CallableFeatureAuditLog`

**final class** · namespace `Renesans\Features\Audit`

- Реализует: `Renesans\Features\Audit\FeatureAuditLogInterface`

**Methods**

- `public function __construct(callable $sink)`
- `public function record(Renesans\Features\Audit\FeatureAuditEvent $event): void`

## `Renesans\Features\Audit\FeatureAuditEvent`

**final readonly class** · namespace `Renesans\Features\Audit`

**Cases / Constants**

- `public const string ACTION_CREATED = 'feature.created'`
- `public const string ACTION_DELETED = 'feature.deleted'`
- `public const string ACTION_UPDATED = 'feature.updated'`

**Properties**

- `public readonly array $details`
- `public readonly int $timestamp`
- `public readonly string $action`
- `public readonly string $actor`
- `public readonly string $flag`

**Methods**

- `public function __construct(int $timestamp, string $action, string $flag, string $actor = 'system', array $details = [])`
- `public function toArray(): array`

## `Renesans\Features\Audit\FeatureAuditLogInterface`

**interface** · namespace `Renesans\Features\Audit`

**Methods**

- `public function record(Renesans\Features\Audit\FeatureAuditEvent $event): void`

## `Renesans\Features\Audit\InMemoryFeatureAuditLog`

**final class** · namespace `Renesans\Features\Audit`

- Реализует: `Renesans\Features\Audit\FeatureAuditLogInterface`

**Methods**

- `public function clear(): void`
- `public function count(): int`
- `public function events(): array`
- `public function record(Renesans\Features\Audit\FeatureAuditEvent $event): void`

## `Renesans\Features\FeatureContext`

**final readonly class** · namespace `Renesans\Features`

**Methods**

- `public function __construct(array $context = [])`
- `public function all(): array`
- `public function bucketKey(): ?string`
- `public function get(string $key, mixed $default = null): mixed`
- `public function has(string $key): bool`
- `public function identities(): array`

## `Renesans\Features\FeatureException`

**class** · namespace `Renesans\Features`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Features\FeatureFlag`

**final readonly class** · namespace `Renesans\Features`

**Properties**

- `public readonly ?string $description`
- `public readonly array $allowList`
- `public readonly array $denyList`
- `public readonly array $variants`
- `public readonly bool $enabled`
- `public readonly int $rolloutPercentage`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, bool $enabled = true, ?string $description = null, int $rolloutPercentage = 100, array $variants = [], array $allowList = [], array $denyList = [])`
- `public static function fromArray(array $data): Renesans\Features\FeatureFlag`
- `public function toArray(): array`

## `Renesans\Features\FeatureManager`

**final class** · namespace `Renesans\Features`

**Methods**

- `public function __construct(Renesans\Features\FeatureStoreInterface $store, bool $defaultEnabled = false, Renesans\Features\Audit\FeatureAuditLogInterface|callable|null $audit = null, ?Closure $clock = null)`
- `public function active(): array`
- `public function all(): array`
- `public function define(Renesans\Features\FeatureFlag $flag, ?string $actor = null): void`
- `public function forget(string $name, ?string $actor = null): void`
- `public function get(string $name): ?Renesans\Features\FeatureFlag`
- `public function has(string $name): bool`
- `public static function inMemory(array $flags = [], bool $defaultEnabled = false, Renesans\Features\Audit\FeatureAuditLogInterface|callable|null $audit = null, ?Closure $clock = null): Renesans\Features\FeatureManager`
- `public function isEnabled(string $name, array $context = []): bool`
- `public function set(Renesans\Features\FeatureFlag $flag, ?string $actor = null): void`
- `public function store(): Renesans\Features\FeatureStoreInterface`
- `public function variant(string $name, array $context = [], string $default = 'default'): string`

## `Renesans\Features\FeatureStoreException`

**class** · namespace `Renesans\Features`

- Наследует: `Renesans\Features\FeatureException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Features\FeatureStoreInterface`

**interface** · namespace `Renesans\Features`

**Methods**

- `public function all(): array`
- `public function delete(string $name): void`
- `public function get(string $name): ?Renesans\Features\FeatureFlag`
- `public function set(Renesans\Features\FeatureFlag $flag): void`

## `Renesans\Features\FeaturesServiceProvider`

**final class** · namespace `Renesans\Features`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Features\InMemoryFeatureStore`

**final class** · namespace `Renesans\Features`

- Реализует: `Renesans\Features\FeatureStoreInterface`

**Methods**

- `public function __construct(array $flags = [])`
- `public function all(): array`
- `public function delete(string $name): void`
- `public function get(string $name): ?Renesans\Features\FeatureFlag`
- `public function set(Renesans\Features\FeatureFlag $flag): void`

## `Renesans\Features\InvalidFeatureFlagException`

**class** · namespace `Renesans\Features`

- Наследует: `Renesans\Features\FeatureException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Features\JsonFileFeatureStore`

**final class** · namespace `Renesans\Features`

- Реализует: `Renesans\Features\FeatureStoreInterface`

**Methods**

- `public function __construct(string $path, ?Psr\Log\LoggerInterface $logger = null)`
- `public function all(): array`
- `public function delete(string $name): void`
- `public function get(string $name): ?Renesans\Features\FeatureFlag`
- `public function set(Renesans\Features\FeatureFlag $flag): void`

## `Renesans\Features\Store\DatabaseFeatureStore`

**final class** · namespace `Renesans\Features\Store`

- Реализует: `Renesans\Features\FeatureStoreInterface`

**Cases / Constants**

- `public const float DEFAULT_CACHE_TTL = 5.0`
- `public const string DEFAULT_TABLE = 'features'`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $table = self::DEFAULT_TABLE, float $cacheTtlSeconds = self::DEFAULT_CACHE_TTL, ?Closure $clock = null)`
- `public function all(): array`
- `public function cacheEnabled(): bool`
- `public function connection(): Renesans\Database\ConnectionInterface`
- `public function delete(string $name): void`
- `public function ensureSchema(): void`
- `public function get(string $name): ?Renesans\Features\FeatureFlag`
- `public function invalidateCache(): void`
- `public function schemaSql(?string $driver = null): string`
- `public function set(Renesans\Features\FeatureFlag $flag): void`
- `public function tableName(): string`

## `Renesans\Features\Store\RedisFeatureStore`

**final class** · namespace `Renesans\Features\Store`

- Реализует: `Renesans\Features\FeatureStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:features:', ?int $ttlSeconds = null)`
- `public function all(): array`
- `public function delete(string $name): void`
- `public function get(string $name): ?Renesans\Features\FeatureFlag`
- `public function prefix(): string`
- `public function set(Renesans\Features\FeatureFlag $flag): void`

