# Renesans Features

Feature flags с подключаемыми хранилищами, контекстными allow/deny-списками, детерминированным процентным rollout и взвешенными вариантами.

## FeatureFlag

```php
use Renesans\Features\FeatureFlag;

$flag = new FeatureFlag(
    name: 'checkout-v2',
    enabled: true,
    description: 'Новый checkout',
    rolloutPercentage: 25,
    variants: ['control' => 50, 'new' => 50],
    allowList: ['alice@example.com'],
    denyList: ['bob@example.com'],
);
```

- `name` — непустая строка;
- `rolloutPercentage` — `0..100` (по умолчанию `100`);
- `variants` — `array<string, int>`, веса неотрицательные, сумма `100` (пустой массив = без вариантов);
- `allowList` / `denyList` — списки непустых строк;
- `toArray()` / `fromArray()` — сериализация для хранилищ.

## FeatureManager

```php
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;

$features = FeatureManager::inMemory([
    'checkout-v2' => new FeatureFlag('checkout-v2', true, null, 25),
], defaultEnabled: false);

$features->isEnabled('checkout-v2', ['id' => 'user-42']);
$features->variant('checkout-v2', ['id' => 'user-42'], 'control');
```

Методы:

- `isEnabled(string $name, array $context = []): bool`;
- `variant(string $name, array $context = [], string $default = 'default'): string`;
- `define(FeatureFlag $flag)` / `set(FeatureFlag $flag)`, `get()`, `has()`, `forget()`, `all()`, `active()` (флаги с `enabled = true`), `store()`;
- `FeatureManager::inMemory(array $flags = [], bool $defaultEnabled = false)`;
- неизвестный флаг: `isEnabled()` возвращает `$defaultEnabled`, `variant()` — `$default`.

### Порядок вычисления `isEnabled`

1. Флаг отсутствует → `$defaultEnabled`.
2. `enabled = false` → `false`.
3. Любой идентификатор контекста в `denyList` → `false` (deny важнее allow).
4. Любой идентификатор в `allowList` → `true` (обход rollout).
5. `rolloutPercentage <= 0` → `false`; `>= 100` → `true`.
6. Для частичного rollout нужен `bucketKey`; без него — `false`.
7. Bucket: `hexdec(hash('crc32b', "$name:$bucketKey")) % 100 < rolloutPercentage`. Значение стабильно для пары флаг+пользователь.

### Контекст и `bucketKey`

`FeatureContext` извлекает `bucketKey` из ключей (в порядке приоритета): `bucketKey`, `id`, `user_id`, `userId`, `email`; поддерживаются как верхний уровень контекста, так и вложенный `user` (`['user' => ['id' => ...]]`). Значения: непустые `string`, `int`, `float`, `Stringable`.

Идентификаторы для allow/deny-списков: `bucketKey`, `id`, `user_id`, `userId`, `email`, `tenant`, `tenant_id`, `tenantId` (верхний уровень и `user`). Сравнение точное, строковое.

### Варианты

`variant()`:

1. Флаг отсутствует/выключен/не прошёл rollout → `$default`.
2. `variants` пуст → `$default`.
3. Без `bucketKey` возвращается единственный вариант, если он один, иначе `$default`.
4. Bucket: `hexdec(hash('crc32b', "$name:variant:$bucketKey")) % 100`; выбирается вариант, в чей накопленный вес попало значение (порядок ключей массива сохраняется). Стабильно для пары флаг+пользователь.

## Хранилища

`FeatureStoreInterface`: `get(string $name): ?FeatureFlag`, `all(): array<string, FeatureFlag>`, `set(FeatureFlag $flag): void`, `delete(string $name): void`.

- `InMemoryFeatureStore(array $flags = [])` — в памяти.
- `ArrayFeatureStore(array $definitions = [])` — из конфиг-массива: значения `FeatureFlag`, `bool` (enabled), `int` (rollout, enabled=true) или массив опций (`description`, `enabled`, `rolloutPercentage`, `variants`, `allowList`, `denyList`; имя берётся из ключа, если `name` не указан). Поддерживает `set()`/`delete()`.
- `JsonFileFeatureStore(string $path, ?LoggerInterface $logger = null)` — персистентный JSON-файл вида `{"flags": {"name": {...}}}`. Запись атомарная (temp-файл в той же директории + `rename`) под эксклюзивной блокировкой `<path>.lock`. Пустой/отсутствующий файл читается как пустой набор. Ошибки чтения/JSON/валидации/записи логируются (если передан логгер) и бросают `FeatureStoreException`. Каталог для записи должен существовать и быть доступен на запись.

Для БД/Redis реализуйте `FeatureStoreInterface` в приложении.

## Исключения

`FeatureException` (базовое), `InvalidFeatureFlagException`, `FeatureStoreException`.
