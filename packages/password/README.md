# renesans/password

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Безопасная работа с паролями на базе встроенного PHP Password API: хеширование с Argon2id по умолчанию, проверка, перехеширование, определение параметров хеша, защита от timing-атак и настраиваемая политика паролей.

Пространство имён: `Renesans\Password`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/password":"0.1.0"}}}'
composer require renesans/password:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6+, расширение `mbstring`, поддержка Argon2id в сборке PHP (`password_algos()` содержит `argon2id`).

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Password\PasswordPolicy;

$hasher = new PasswordHasher();

$hash = $hasher->hash('Str0ng!Passw0rd');
$isValid = $hasher->verify('Str0ng!Passw0rd', $hash);

$newHash = $hasher->verifyAndRehash('Str0ng!Passw0rd', $hash);
if ($newHash !== null) {
    // сохранить новый хеш
}

if ($hasher->needsRehash($hash)) {
    // хеш создан со старыми параметрами или другим алгоритмом
}

$info = $hasher->info($hash);
if ($info !== null) {
    $algorithm = $info->algorithm;
    $memory = $info->memoryCost();
}

$policy = new PasswordPolicy();

$result = $policy->validate('weak');
if (!$result->isValid()) {
    $errors = $result->getErrors();
}

try {
    $policy->assertValid('weak');
} catch (\Renesans\Password\PasswordPolicyException $e) {
    $errors = $e->getErrors();
}
```

### Защита от timing-атак

При проверке пароля для несуществующего пользователя не пропускайте проверку целиком — иначе время ответа раскроет наличие учётной записи. Метод `verifyDummy()` всегда возвращает `false`, но выполняет `password_verify()` над фиктивным хешем, созданным с параметрами текущего хешера. `precomputeDummyHash()` (или `dummyHash()`) заранее вычисляет и кеширует фиктивный хеш, чтобы не тратить время на его генерацию в запросе.

```php
$dummy = $hasher->precomputeDummyHash();

$user = $repository->findByEmail($email);

if ($user === null) {
    $hasher->verifyDummy($password);
    // вернуть общую ошибку аутентификации
}

$valid = $user !== null && $hasher->verify($password, $user->passwordHash);
```

## API

### `PasswordAlgorithm`

Backed enum (`string`):

| Case | Значение | `passwordAlgo()` |
|------|----------|------------------|
| `Argon2id` (по умолчанию) | `argon2id` | `PASSWORD_ARGON2ID` |
| `Argon2i` | `argon2i` | `PASSWORD_ARGON2I` |
| `Bcrypt` | `bcrypt` | `PASSWORD_BCRYPT` |

Методы:

- `PasswordAlgorithm::default(): PasswordAlgorithm` — возвращает `Argon2id`.
- `hashPrefix(): string` — префикс алгоритма в хеше (`argon2id`, `argon2i`, `2y`).
- `isAvailable(): bool` — доступен ли алгоритм в текущей сборке PHP.
- `assertAvailable(): void` — бросает `PasswordException`, если алгоритм недоступен.
- `passwordAlgo(): string` — возвращает соответствующую константу `PASSWORD_*`, предварительно проверяя доступность.

### `PasswordHasherOptions`

Readonly-класс параметров хеширования:

| Параметр | По умолчанию | Описание |
|----------|--------------|----------|
| `algorithm` | `PasswordAlgorithm::Argon2id` | Алгоритм |
| `memoryCost` | `65536` | Память Argon2 в KiB |
| `timeCost` | `4` | Число проходов Argon2 |
| `threads` | `2` | Число потоков Argon2 |
| `hashLength` | `null` | Желаемая длина хеша Argon2 (16–1024), `null` — по умолчанию PHP |
| `bcryptCost` | `12` | Cost для bcrypt (4–31) |

Валидация: `memoryCost >= 8` и `memoryCost >= 8 * threads`, `timeCost >= 1`, `threads >= 1`, `bcryptCost` в диапазоне 4–31, `hashLength` в диапазоне 16–1024. При нарушении бросается `InvalidArgumentException`.

`toPhpOptions()` формирует опции для `password_hash()`: для bcrypt только `['cost' => ...]`, для Argon2 — `memory_cost`, `time_cost`, `threads` и `hash_length` (если задан; встроенный PHP Password API может игнорировать `hash_length` и использовать длину по умолчанию). `withAlgorithm()` возвращает копию с другим алгоритмом.

Дефолты Argon2id соответствуют классу OWASP (64 MiB, 4 прохода, 2 потока).

### `PasswordHasher`

```php
$hasher = new PasswordHasher(); // Argon2id с дефолтными опциями
$hasher = new PasswordHasher(new PasswordHasherOptions(
    algorithm: PasswordAlgorithm::Bcrypt,
    bcryptCost: 12,
));
```

Методы:

- `options(): PasswordHasherOptions` — текущие опции.
- `hash(string $password): string` — хеширует пароль, в том числе пустой. Для bcrypt пароль длиннее 72 байт бросает `PasswordException` (PHP 8.6 `password_hash()` больше не усекает его молча; проверяйте длину политикой `PasswordPolicy::forHasher()`/`bcryptCompatible()`); для Argon2id ограничения нет.
- `verify(string $password, string $hash): bool` — проверяет пароль; для невалидных/битых/неподдерживаемых хешей возвращает `false`, не бросая исключений.
- `needsRehash(string $hash): bool` — `true`, если алгоритм или параметры не совпадают с текущими опциями; для невалидного хеша также `true`.
- `verifyAndRehash(string $password, string $hash): ?string` — возвращает новый хеш, если пароль верный и требуется перехеширование; иначе `null` (неверный пароль, отсутствие необходимости, невалидный хеш). Удобно для постепенной миграции bcrypt/Argon2i на Argon2id.
- `info(string $hash): ?PasswordHashInfo` — разобранная информация о хеше или `null` для битого/невалидного хеша.
- `infoOrFail(string $hash): PasswordHashInfo` — то же, но бросает `InvalidPasswordHashException`.
- `algo(string $hash): ?PasswordAlgorithm` — алгоритм хеша или `null`.
- `precomputeDummyHash(): string` — вычисляет и кеширует фиктивный хеш с текущими опциями.
- `dummyHash(): string` — возвращает кешированный фиктивный хеш, создавая его при необходимости.
- `verifyDummy(string $password): bool` — выполняет `password_verify()` над фиктивным хешем и всегда возвращает `false`; исключений не бросает.

Поддерживаются форматы Argon2id (`$argon2id$`), Argon2i (`$argon2i$`) и bcrypt (`$2y$`, `$2a$`, `$2b$`). Для bcrypt из `$2a$`/`$2b$` `needsRehash()` вернёт `true`, и `verifyAndRehash()` обновит хеш до `$2y$` или текущего алгоритма.

### `PasswordHashInfo`

Readonly-объект: `algorithm: PasswordAlgorithm`, `prefix: string`, `options: array<string, int>`. Методы `memoryCost()`, `timeCost()`, `threads()`, `bcryptCost()` возвращают соответствующий параметр или `null`. Статический `PasswordHashInfo::tryFromHash(string $hash): ?self` разбирает строку хеша.

### `PasswordPolicy`

Readonly-класс правил валидации пароля:

| Параметр | По умолчанию | Описание |
|----------|--------------|----------|
| `minLength` | `8` | Минимальная длина в символах UTF-8 |
| `maxLength` | `128` | Максимальная длина в символах UTF-8 (`null` — без ограничения) |
| `maxBytes` | `null` | Максимальная длина в байтах (`null` — без ограничения) |
| `requireUppercase` | `true` | Требовать заглавную букву (`\p{Lu}`) |
| `requireLowercase` | `true` | Требовать строчную букву (`\p{Ll}`) |
| `requireDigit` | `true` | Требовать цифру (`\p{Nd}`) |
| `requireSymbol` | `false` | Требовать символ (не буква, не цифра, не пробел) |
| `forbidWhitespace` | `false` | Запретить любой пробельный символ |

Длина считается в Unicode-символах через `mb_strlen`, поэтому многобайтовые пароли обрабатываются корректно. По умолчанию `maxBytes` не ограничен, чтобы не ломать длинные пароли для Argon2id. Для соответствия hasher используйте `PasswordPolicy::forHasher(PasswordHasher $hasher)` или `PasswordPolicy::fromHasherOptions(PasswordHasherOptions $options)`: для `PasswordAlgorithm::Bcrypt` политика автоматически получает `maxBytes: 72`, для Argon2 — без байтового лимита. Для совместимости с bcrypt (лимит 72 байта) также доступна `PasswordPolicy::bcryptCompatible()` (то же, что `new PasswordPolicy(maxBytes: 72)`). `PasswordPolicy::defaults()` возвращает политику с дефолтами (без `maxBytes`). `PasswordResetManager` по умолчанию использует `PasswordPolicy::forHasher($hasher)`. Некорректная конфигурация (`minLength < 0`, `maxLength < minLength`, `maxBytes < 1`) бросает `InvalidArgumentException`.

Методы:

- `validate(string $password): PasswordPolicyResult` — возвращает результат со всеми нарушениями.
- `assertValid(string $password): void` — бросает `PasswordPolicyException`, если пароль не соответствует политике.

### `PasswordPolicyResult`

Readonly-объект: `isValid(): bool`, `getErrors(): list<string>`, `firstError(): ?string`, `count(): int`.

## Исключения

Все исключения наследуют `Renesans\Password\PasswordException extends RuntimeException`:

- `PasswordException` — базовое исключение (недоступный алгоритм, ошибка хеширования, в т.ч. bcrypt-пароль >72 байт в `PasswordHasher::hash()`).
- `InvalidPasswordHashException` — бросается `infoOrFail()` для невалидного/неподдерживаемого хеша.
- `PasswordPolicyException` — бросается `assertValid()`; содержит `getResult(): PasswordPolicyResult` и `getErrors(): list<string>`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/password/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/password
```
