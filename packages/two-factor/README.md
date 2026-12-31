# renesans/two-factor

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Двухфакторная аутентификация для Renesans: TOTP (RFC 6238) и HOTP (RFC 4226), recovery/backup-коды, защита от replay, хранилища секретов и кодов, а также challenge-flow для входа через сессии и `AuthManager`.

Пространство имён: `Renesans\TwoFactor`.

Пакет использует `renesans/auth`, `renesans/session`, `renesans/password`, `renesans/http-message` и PSR-15.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/two-factor":"0.1.0"}}}'
composer require renesans/two-factor:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6+ (`strict_types=1`, PSR-12, PHPStan level 8).

## Быстрый старт: TOTP enrollment + confirm + login

```php
<?php

declare(strict_types=1);

use Renesans\Auth\AuthManager;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\SessionGuard;
use Renesans\Password\PasswordHasher;
use Renesans\TwoFactor\InMemoryRecoveryCodeStore;
use Renesans\TwoFactor\InMemoryTimeStepStore;
use Renesans\TwoFactor\InMemoryTwoFactorStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\TwoFactorChallengeManager;
use Renesans\TwoFactor\TwoFactorLoginService;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;

$hasher = new PasswordHasher();
$options = new TwoFactorOptions(issuer: 'Renesans');

$twoFactorStore = new InMemoryTwoFactorStore();
$recoveryCodeManager = new RecoveryCodeManager($hasher, $options->recoveryOptions(), $options->recoveryPepper);
$recoveryStore = new InMemoryRecoveryCodeStore($recoveryCodeManager);
$timeStepStore = new InMemoryTimeStepStore($options->clock);
$twoFactor = TwoFactorManager::create($options, $twoFactorStore, $recoveryStore, $hasher, $timeStepStore);

$provider = new InMemoryUserProvider();
$rememberMe = new RememberMeManager(
    new \Renesans\Auth\InMemoryRememberTokenStore(),
    $provider,
    new RememberMeOptions(lifetime: 3600),
);
$auth = new AuthManager(
    new SessionGuard($provider),
    new PasswordAuthenticator($provider, $hasher),
    null,
    $rememberMe,
);

$challenges = new TwoFactorChallengeManager($options);
$loginService = new TwoFactorLoginService($twoFactor, $challenges);
```

### 1. Начало enrollment

`beginEnrollment()` генерирует секрет и recovery-коды, но **не включает** 2FA. Возвращается `EnrollmentResult`:

- `secret` — raw bytes секрета (показывать приложению только для настройки аутентификатора, не логировать);
- `uri` — `otpauth://totp/...` для QR-кода;
- `recoveryCodes` — открытые коды, показываются пользователю один раз;
- `hashedRecoveryCodes` — хеши для сохранения;
- `secretBase32()` — base32-представление секрета.

```php
$enrollment = $twoFactor->beginEnrollment('user-1', 'alice@example.com');

// Отдать пользователю QR: $enrollment->uri
// Показать один раз: $enrollment->recoveryCodes
```

`confirmEnrollment()` проверяет TOTP-код по временному (pending) секрету с защитой от replay. При успехе секрет становится активным, сохраняются recovery-хеши, пользователь включается. При ошибке pending-состояние остаётся.

```php
$confirmed = $twoFactor->confirmEnrollment('user-1', $code);
$twoFactor->status('user-1'); // true после подтверждения
```

Отменить незавершённое подключение: `$twoFactor->cancelEnrollment('user-1')`. Проверить наличие pending-секрета: `$twoFactor->hasPendingEnrollment('user-1')`.

### 2. Проверка кодов

`TwoFactorManager::verify(string $userId, string $code): bool`:

- если `code` после удаления пробелов состоит из цифр длины `digits` — проверяет TOTP по активному секрету с replay-защитой;
- иначе нормализует и потребляет recovery-код (одноразовый, удаляется из хранилища);
- для выключенного 2FA всегда `false`.

Также доступны `verifyTotp()`, `verifyRecoveryCode()`, `regenerateRecoveryCodes()`, `remainingRecoveryCodes()`.

```php
$twoFactor->verify('user-1', '123456');
$twoFactor->verify('user-1', 'ABCDE-FGHJK');

$regenerated = $twoFactor->regenerateRecoveryCodes('user-1'); // ?RecoveryCodesResult
```

Отключение требует валидный TOTP- или recovery-код и очищает recovery-коды:

```php
$disabled = $twoFactor->disable('user-1', $codeOrRecoveryCode);
```

## TOTP и HOTP

### `Totp` (RFC 6238)

```php
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpAlgorithm;

$totp = new Totp(
    algorithm: TotpAlgorithm::Sha1,
    digits: 6,
    period: 30,
    clock: $clock, // ?\Closure(): int
);

$secret = $totp->generateSecret(20); // raw bytes, 16..1024, рекомендуется 20/32
$code = $totp->codeAt($secret);      // текущее время
$code = $totp->codeAt($secret, 59);
$code = $totp->code($secret, 1);     // по номеру шага
$step = $totp->timeStep(59);         // intdiv(59, 30)

$valid = $totp->verify($secret, $userCode, timestamp: 59, window: 1, matchedStep: $matchedStep);
```

- `TotpAlgorithm`: `Sha1` (по умолчанию), `Sha256`, `Sha512`; методы `hmacAlgorithm()`, `uriName()` (`SHA1`/`SHA256`/`SHA512`).
- `digits` допускается 6..8 (стандартные 6 или 8), `period` > 0, `window` >= 0.
- `verify()` нормализует пробелы в коде, отклоняет нецифровые символы и неверную длину, проверяет шаги `[-window, +window]` через `hash_equals()`, возвращает совпавший шаг в `$matchedStep`.
- `TotpGenerator` — совместимый алиас-наследник `Totp`.

### `Hotp` (RFC 4226)

```php
use Renesans\TwoFactor\Hotp;

$hotp = new Hotp(TotpAlgorithm::Sha1, 6);

$code = $hotp->code($secret, $counter);        // 6 цифр по умолчанию
$code = $hotp->code($secret, $counter, 8);     // override digits (6..8)
$valid = $hotp->verify($secret, $userCode, counter: 10, window: 1, matchedCounter: $matched);
$resynced = $hotp->resync($secret, $userCode, lastCounter: 10, lookahead: 10, matchedCounter: $matched);
```

- `verify()` проверяет окно `[-window, +window]` вокруг `counter` (с отбрасыванием отрицательных значений), constant-time.
- `resync()` ищет код в диапазоне `lastCounter .. lastCounter + lookahead` и возвращает найденный counter или `null`.

### `Base32`

`Renesans\TwoFactor\Base32` — helper без padding:

```php
$encoded = Base32::encode($binary); // A-Z, 2-7, верхний регистр
$binary = Base32::decode($encoded); // принимает пробелы, '=', нижний регистр
```

Недопустимые символы, `=` в середине, некорректная длина и ненулевые padding-биты дают `InvalidArgumentException`.

### `TotpManager` / `TotpService`: URI и replay-защита

```php
use Renesans\TwoFactor\InMemoryTimeStepStore;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpManager;

$timeStepStore = new InMemoryTimeStepStore($clock);
$manager = new TotpManager(new Totp(clock: $clock), $timeStepStore, $clock, window: 1);

$uri = $manager->provisioningUri(
    issuer: 'Renesans Security',
    accountName: 'alice@example.com',
    secretBytes: $secret,
    digits: 8,
    period: 60,
    algorithm: \Renesans\TwoFactor\TotpAlgorithm::Sha256,
);
// otpauth://totp/Renesans%20Security%3Aalice%40example.com?secret=...&issuer=Renesans%20Security&algorithm=SHA256&digits=8&period=60

$valid = $manager->verifyWithReplayProtection(
    identifier: 'user-1',
    secretBytes: $secret,
    code: $userCode,
    timestamp: null,
    window: null,
    matchedStep: $matchedStep,
);
```

`provisioningUri()` формирует только TOTP URI; label и query кодируются через `rawurlencode`/RFC 3986 (`%20`, а не `+`), secret — base32 без padding. Пустые issuer/account/secret, неверные digits/period отклоняются.

`verifyWithReplayProtection()` после успешной проверки резервирует совпавший шаг в `TimeStepStoreInterface` по ключу `identifier` (обычно user/secret id). Повторный или более старый шаг отклоняется.

```php
interface TimeStepStoreInterface
{
    public function reserve(string $key, int $step, int $expiresAt): bool; // true, если шаг ещё не использован
    public function cleanup(int $now): int;                              // удаляет истёкшие записи, возвращает количество
}
```

`InMemoryTimeStepStore` хранит последний использованный шаг (`lastUsed(string $key): ?int`) и записи с TTL; `reserve()` отклоняет шаг `<= lastUsed`, уже использованный шаг и `expiresAt <= now`, `cleanup()` удаляет истёкшие записи, сохраняя монотонный `lastUsed`, `clear()` очищает всё. Хранилище в памяти подходит только для тестов и одного процесса: в многопроцессной среде у каждого воркера будет собственная копия и replay-защита не будет общей. Для распределённого приложения используйте `RedisTimeStepStore`, `DatabaseTimeStepStore` из `renesans/auth-storage-two-factor` или другую общую реализацию поверх Redis/БД.

`TotpService` — алиас-наследник `TotpManager`.

## Recovery/backup-коды

`RecoveryCodeOptions` (readonly):

| Параметр | По умолчанию | Описание |
|---|---|---|
| `count` | `10` | количество кодов (1..100) |
| `length` | `10` | длина символов без дефисов (4..128) |
| `segments` | `2` | число групп, `length` должно делиться на `segments` |
| `pepper` | `null` | секрет HMAC для `r1$`-хешей (`null` — встроенный дефолт `renesans-recovery-code-v1`; для production задайте стабильный секрет/`TwoFactorOptions::$recoveryPepper`) |

Алфавит `RecoveryCodeOptions::ALPHABET` — 32 символа `ABCDEFGHJKLMNPQRSTUVWXYZ23456789` (без `I`, `O`, `0`, `1`). При `length: 10, segments: 2` код имеет формат `ABCDE-FGHJK`.

`RecoveryCodeManager(PasswordHasher $hasher, RecoveryCodeOptions $options = new RecoveryCodeOptions(), ?string $pepper = null)`:

- `generate(?int $count = null): RecoveryCodesResult` — генерирует коды через `random_int()`, возвращает `plainCodes` (с дефисами для показа один раз) и `hashedCodes`. Новые хеши — `r1$<hex-salt>$<hmac-sha256>`: `hash_hmac('sha256', $salt . ':' . $normalized, $pepper ?? 'renesans-recovery-code-v1')`.
- `normalize(string $code): string` — удаляет пробелы/дефисы и приводит к верхнему регистру.
- `verify(string $code, array $hashedCodes): ?int` — нормализует ввод (регистр, пробелы, дефисы): для `r1$`-хешей проверяет HMAC constant-time, для legacy Argon2/bcrypt-хешей — через `PasswordHasher::verify()` (обратная совместимость old→new); возвращает индекс совпавшего хеша или `null`.
- `verifyAndConsume(string $code, array $hashedCodes, ?int &$index = null): ?array` — при успехе возвращает оставшиеся хеши (использованный удалён), иначе `null`.

**BC/pepper:** новый код (`r1$`) не понимает старая версия пакета — при rolling-деплое/откате старые recovery-хеши продолжат проверяться, но новые `r1$` нет. Pepper должен быть стабильным между релизами/репликами (смена pepper делает существующие `r1$`-хеши невалидными; пользователям потребуется `regenerateRecoveryCodes()`). Legacy Argon2-хеши читаются через `PasswordHasher`.

```php
$result = $recoveryCodeManager->generate();
// $result->plainCodes — показать пользователю один раз
// $result->hashedCodes — сохранить

$remaining = $recoveryCodeManager->verifyAndConsume($input, $storedHashes, $index);
```

`RecoveryCodeStoreInterface`:

- `store(string $userId, array $hashedCodes): void` — заменяет набор хешей;
- `get(string $userId): array` — список хешей;
- `consume(string $userId, string $code): bool` — проверяет и удаляет использованный код;
- `count(string $userId): int` — сколько кодов осталось;
- `regenerate(string $userId, ?int $count = null): RecoveryCodesResult` — генерирует новый набор, сохраняет хеши и возвращает открытые коды;
- `clear(string $userId): void`.

`InMemoryRecoveryCodeStore(RecoveryCodeManager $manager)` реализует интерфейс в памяти, плюс `has(string $userId): bool`.

**Hasher и pepper.** Новые recovery-коды хешируются HMAC-SHA256 с pepper (не `PasswordHasher`); `PasswordHasher` используется только для проверки legacy Argon2/bcrypt-хешей, поэтому в production передавайте hasher с продакшн-опциями (Argon2id по умолчанию). В тестах для скорости создавайте `PasswordHasher` с `PasswordHasherOptions(memoryCost: 1024, timeCost: 1, threads: 1, bcryptCost: 4)`. Задайте `recoveryPepper`/`pepper` из стабильного секрета (например, `APP_KEY`) и не меняйте его без перегенерации кодов. Не храните открытые коды и не логируйте их.

## Хранилища секретов TOTP

`TwoFactorStoreInterface` разделяет активный секрет, pending-секрет enrollment, pending recovery-хеши и статус включения:

- `storeSecret(string $userId, string $secretBytes): void`, `getSecret(string $userId): ?string`;
- `storePendingSecret()`, `getPendingSecret()`, `clearPendingSecret()`;
- `storePendingRecoveryCodes(string $userId, array $hashedCodes): void`, `getPendingRecoveryCodes()`, `clearPendingRecoveryCodes()`;
- `enable(string $userId): void`, `disable(string $userId): void`, `isEnabled(string $userId): bool`;
- `delete(string $userId): void` — удаляет секрет, pending-состояние, recovery-хеши и статус.

`InMemoryTwoFactorStore` — реализация в памяти для тестов/примеров. `enable()` без сохранённого секрета бросает `TwoFactorException`. Секреты хранятся как raw bytes и не должны логироваться. В persistent-хранилищах (`DatabaseTwoFactorStore` из `renesans/auth-storage-two-factor`, `RedisTwoFactorStore`) TOTP-секреты шифруются приложением через `Renesans\Encryption\Encrypter` с ключом вне БД/Redis и AAD, привязанным к `userId` и полю (`secret`/`pending_secret`); plaintext/base64 в хранилище недопустимы. `TwoFactorManager` не смешивает активный и pending-секреты: новый enrollment не меняет активный секрет до `confirmEnrollment()`.

### Миграция старых TOTP-секретов

**BC:** старые base64/plaintext-секреты в `DatabaseTwoFactorStore`/`RedisTwoFactorStore` не читаются (fail-closed `TwoFactorException`), а ключ `APP_KEY`/callbacks должен быть стабильным — смена ключа делает сохранённые AEAD-секреты нечитаемыми. Варианты миграции:

1. **Re-enrollment (рекомендуется):** для затронутых пользователей сбросить 2FA-состояние (`TwoFactorStoreInterface::delete`/административный сброс), затем они проходят `beginEnrollment()` + `confirmEnrollment()` заново и получают новые TOTP-секрет и recovery-коды.
2. **Одноразовая миграция с известным старым ключом:** расшифруйте старую base64-строку известным ключом и сохраните raw-секрет через переданный store с новыми callbacks (`storeSecret`/`enable`), не меняя текущий активный секрет пользователя; для recovery-кодов перегенерируйте их (`regenerateRecoveryCodes()`), если старые хеши не подходят. Проведите миграцию в maintenance-окне или для каждого пользователя отдельно, после чего удалите legacy-пути из кода.

`Encrypter::fromSecret($key, 'default')` (как в `skeleton`) использует пустую соль и совместим по выводу с `0.1.0`; при использовании `KeyRing`/непустой соли см. миграцию HKDF в `packages/encryption/README.md`.

### Redis-хранилища

Пакет поставляет три реализации поверх `renesans/redis` (`RedisClient`):

- `RedisTwoFactorStore(RedisClient $redis, string $prefix = 'renesans:two_factor:', ?Closure $clock = null, ?callable $encrypt = null, ?callable $decrypt = null)` — хранит состояние пользователя в Redis-хэше с префиксом `prefix . $userId`: `secret` и `pending_secret` в виде AEAD-шифротекста (callbacks `encrypt(string $plaintext, string $aad): string` / `decrypt(string $ciphertext, string $aad): string`, например методы `Renesans\Encryption\Encrypter`; AAD — `userId` + поле), `pending_recovery_codes` в JSON, `enabled`, `enabled_at`, `created_at`, `updated_at`. Без callbacks операции с секретами fail-closed (`TwoFactorException`), plaintext/base64 не пишутся; при неверном ключе/повреждённом шифротексте или legacy base64 `getSecret()`/`getPendingSecret()`/`getEnabledSecret()` бросают `TwoFactorException`. `enable()` атомарно проверяет наличие секрета через Lua и бросает `TwoFactorException`, если секрета нет. Секреты не попадают в исключения и логи; `getPendingRecoveryCodes()` валидирует JSON-список.
- `RedisRecoveryCodeStore(RedisClient $redis, RecoveryCodeManager $manager, string $prefix = 'renesans:recovery_codes:')` — хранит JSON-список уже захэшированных recovery-кодов по ключу `prefix . $userId`. `consume()` проверяет код через `RecoveryCodeManager` и удаляет совпавший хэш атомарным compare-and-swap Lua-скриптом (`GET` + сравнение + `SET`/`DEL`), поэтому один код нельзя погасить дважды при гонке. Поддерживает `store/get/consume/count/regenerate/clear/has`; при повреждённом JSON бросает `RecoveryCodeException`.
- `RedisTimeStepStore(RedisClient $redis, string $prefix = 'renesans:time_step:', ?Closure $clock = null)` — replay-защита TOTP. Хранит монотонный `lastUsed` по ключу (`last:<key>`), использованный шаг (`used:<key>:<step>` со значением `expiresAt` и TTL до истечения) и индекс истечения в sorted set (`expiry`). `reserve()` атомарно через Lua отклоняет шаг `<= lastUsed`, уже занятый/неистёкший шаг и `expiresAt <= now`. `cleanup(int $now)` удаляет истёкшие записи через индекс и возвращает количество удалённых, сохраняя `lastUsed`; `lastUsed(string $key): ?int`, `clear()` очищает все ключи префикса.

Пример сборки `TwoFactorManager` с Redis-хранилищами:

```php
use Renesans\\Encryption\\Encrypter;
use Renesans\\Redis\\RedisClient;
use Renesans\\TwoFactor\\RedisRecoveryCodeStore;
use Renesans\\TwoFactor\\RedisTimeStepStore;
use Renesans\\TwoFactor\\RedisTwoFactorStore;
use Renesans\\TwoFactor\\RecoveryCodeManager;
use Renesans\\TwoFactor\\Totp;
use Renesans\\TwoFactor\\TotpManager;
use Renesans\\TwoFactor\\TwoFactorManager;

$encrypter = Encrypter::fromSecret($appKey, 'default'); // $appKey — секрет вне Redis, >= 32 символов
$snapshotStore = new RedisTwoFactorStore(
    $redis,
    'app:2fa:',
    $clock,
    static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
    static fn (string $ciphertext, string $aad): string => $encrypter->decrypt($ciphertext, $aad),
);
$recoveryCodeManager = new RecoveryCodeManager($hasher, $options->recoveryOptions(), $options->recoveryPepper);
$recoveryStore = new RedisRecoveryCodeStore($redis, $recoveryCodeManager, 'app:2fa:recovery:');
$timeStepStore = new RedisTimeStepStore($redis, 'app:2fa:time_step:', $clock);
$totpManager = new TotpManager(new Totp(clock: $clock), $timeStepStore, $clock, $options->window);
$twoFactor = new TwoFactorManager(
    $options,
    $snapshotStore,
    $recoveryStore,
    $totpManager,
    $recoveryCodeManager,
);
```

Все операции `RedisClient` (и, следовательно, Redis-хранилищ) выполняются внутри корутины `renesans/coroutine`.

## Challenge-flow, Session и AuthManager

Поток входа с 2FA:

1. Проверьте пароль **без** немедленного логина. Используйте `PasswordAuthenticator::validate($credentials)` (он проверяет пароль, делает dummy-проверку для несуществующих пользователей и rehash) или готовый `TwoFactorLoginService::attempt()`.
2. Если у пользователя `$twoFactor->status($userId)` — сохраните pending challenge в `Session` (атрибут `Session::class` от `SessionMiddleware`), **не вызывая** `AuthManager::login()` и не записывая `auth.user_id`. Иначе — обычный `$auth->login($request, $user, $remember)`.
3. На маршруте подтверждения кода вызовите `$loginService->verifyCode($request, $code, $auth, $provider)`.

> Не используйте `AuthManager::attempt()` для пользователей с включённой 2FA: `attempt()` сразу логинит в сессию и выпускает remember-cookie до второго фактора. Используйте `TwoFactorLoginService::attempt()` (или `PasswordAuthenticator::validate()` + ветку `start/login`). `TwoFactorLoginService` использует `UserProviderInterface::retrieveById()` и `AuthManager::login()` после успешного кода, поэтому remember-me и ротация сессии работают штатно.

### `attempt()` — сквозной вход через `TwoFactorLoginService`

Передайте в конструктор `PasswordAuthenticator` и `AuthManager` (опциональные параметры — существующие вызовы с двумя аргументами `$twoFactor, $challenges` остаются совместимыми, но для `attempt()` оба обязательны):

```php
use Renesans\\Auth\\AuthManager;
use Renesans\\Auth\\PasswordAuthenticator;
use Renesans\\TwoFactor\\TwoFactorLoginService;

$authenticator = new PasswordAuthenticator($provider, $hasher);
$loginService = new TwoFactorLoginService($twoFactor, $challenges, $authenticator, $auth);

$result = $loginService->attempt($request, [
    'email' => $email,
    'password' => $password,
], remember: $remember);

if ($result->isFailed()) {
    // неверный email/пароль, сессия и remember-cookie не изменены
} elseif ($result->isAuthenticated()) {
    // 2FA выключена: AuthManager::login() уже выполнен, пользователь в сессии
    $user = $result->user;
} elseif ($result->isChallengeRequired()) {
    // 2FA включена: challenge сохранён в Session, логина НЕТ
    $challenge = $result->challenge;
    // редирект на форму ввода кода
}
```

`TwoFactorAttemptResult` (readonly): публичные поля `status` (`failed` / `authenticated` / `challenge_required`), `user`, `challenge`; константы `STATUS_FAILED`, `STATUS_AUTHENTICATED`, `STATUS_CHALLENGE_REQUIRED` и методы `isFailed()`, `isAuthenticated()`, `isChallengeRequired()`.

Поведение `attempt()`:

- проверяет credentials через `PasswordAuthenticator::validate()`; при ошибке возвращает `failed()` без каких-либо изменений сессии;
- если у пользователя 2FA не включена — сразу вызывает `$auth->login($request, $user, $remember)` и возвращает `authenticated($user)`;
- если 2FA включена — вызывает `TwoFactorChallengeManager::begin($request, $userId, $remember)` и возвращает `challengeRequired($challenge)` **без логина**, remember-cookie и записи `auth.user_id`.

### Middleware и пример обработчиков

Маршрут подтверждения кода защищается `TwoFactorChallengeMiddleware` (или его алиасом `RequireTwoFactorChallengeMiddleware`): при отсутствии активного, истёкшего или исчерпанного challenge он очищает его и возвращает `401` либо ваш `ResponseInterface`/callable `fn (ServerRequestInterface): ResponseInterface`.

```php
use Psr\\Http\\Message\\ResponseInterface;
use Psr\\Http\\Message\\ServerRequestInterface;
use Renesans\\Auth\\AuthMiddleware;
use Renesans\\TwoFactor\\ChallengeExpiredException;
use Renesans\\TwoFactor\\TooManyAttemptsException;
use Renesans\\TwoFactor\\TwoFactorChallengeMiddleware;

// POST /login
$result = $loginService->attempt($request, [
    'email' => $email,
    'password' => $password,
], remember: $remember);

if ($result->isFailed()) {
    // 422/401 неверные учётные данные
}

if ($result->isChallengeRequired()) {
    // редирект на /two-factor/challenge
}
// $result->isAuthenticated() — редирект в приложение

// POST /two-factor/challenge — маршрут обёрнут TwoFactorChallengeMiddleware
try {
    $loggedIn = $loginService->verifyCode($request, $codeInput, $auth, $provider);
} catch (ChallengeExpiredException|TooManyAttemptsException) {
    // challenge уже очищен, вернуть на /login
}

if ($loggedIn === null) {
    // неверный код; число попыток увеличено, после лимита challenge очищен
}
```

Пример сборки middleware с кастомным ответом:

```php
$challengeMiddleware = new TwoFactorChallengeMiddleware(
    $challenges,
    new \\Renesans\\Http\\Message\\Response(303, ['Location' => '/login'], ''),
);
// или новый RequireTwoFactorChallengeMiddleware($challenges);
```

Рекомендуемый порядок middleware:

```text
CookieMiddleware (при использовании cookies)
  -> SessionMiddleware
  -> AuthMiddleware
  -> TwoFactorChallengeMiddleware (только для маршрута ввода 2FA-кода)
  -> обработчик
```

`SessionMiddleware` обязан выполняться до `TwoFactorLoginService`: и `SessionGuard`, и `SessionTwoFactorChallengeStore` берут `Session` из атрибута запроса.

`TwoFactorLoginService`:

- `attempt(ServerRequestInterface $request, array $credentials, bool $remember = false): TwoFactorAttemptResult` — сквозной вход с проверкой пароля, немедленным логином при выключенной 2FA или pending challenge при включённой; требует переданных в конструктор `PasswordAuthenticator` и `AuthManager`, иначе бросает `TwoFactorException`.
- `start(ServerRequestInterface $request, UserInterface $user, bool $remember = false): TwoFactorChallenge` — требует `status(userId)`, иначе `TwoFactorNotEnabledException`.
- `verifyCode(ServerRequestInterface $request, string $code, AuthManager $auth, UserProviderInterface $provider): ?UserInterface` — читает challenge из `Session`; при отсутствии возвращает `null`; при истечении очищает и бросает `ChallengeExpiredException`; при достигнутом лимите очищает и бросает `TooManyAttemptsException`; при неверном коде увеличивает `attempts`, после достижения `maxAttempts` очищает и бросает `TooManyAttemptsException`, иначе возвращает `null`; при успехе находит пользователя через `retrieveById()`, вызывает `$auth->login($request, $user, $challenge->remember)`, очищает challenge и возвращает пользователя. Recovery-код потребляется через `TwoFactorManager` (в том числе из `RedisRecoveryCodeStore`).
- `cancel(ServerRequestInterface $request): void` — очищает challenge.
- `pendingUserId(ServerRequestInterface $request): ?string`.

### `TwoFactorChallenge` и хранилище

`TwoFactorChallenge` (readonly): `userId`, `remember`, `expiresAt`, `attempts`; методы `isExpired(int $now): bool`, `isExhausted(int $maxAttempts): bool`, `withAttempt(): self`, `toArray()`, `fromArray(array): ?self`.

`TwoFactorChallengeStoreInterface`: `get(ServerRequestInterface $request): ?TwoFactorChallenge`, `put(ServerRequestInterface $request, TwoFactorChallenge $challenge): void`, `remove(ServerRequestInterface $request): void`.

`SessionTwoFactorChallengeStore(string $sessionKey = 'auth.two_factor_challenge')` — хранит challenge как массив в `Session` из `SessionMiddleware::sessionFromRequest($request)`; без сессии `put()` бросает `TwoFactorException`, `get()` возвращает `null`, `remove()` — no-op. Ключ сессии настраивается для изоляции нескольких сценариев.

`TwoFactorChallengeManager(TwoFactorOptions $options, TwoFactorChallengeStoreInterface $store = new SessionTwoFactorChallengeStore())`:

- `begin($request, string $userId, bool $remember = false): TwoFactorChallenge` — создаёт challenge с `expiresAt = now + challengeTtl` и сохраняет в Session;
- `current()`, `isPending()` (не истёк и не исчерпан), `pendingUserId()`;
- `recordFailure()` — увеличивает `attempts`, при достижении `maxAttempts` очищает и возвращает `null`;
- `complete()`, `clear()`, `options()`, `store()`.

`TwoFactorChallengeMiddleware` / `RequireTwoFactorChallengeMiddleware` — PSR-15 middleware для маршрута подтверждения кода. Если активного challenge нет (или он истёк/исчерпан — тогда очищается), возвращает `401` `Two-factor challenge required` либо кастомный `ResponseInterface`/callable `fn (ServerRequestInterface): ResponseInterface`. Если challenge активен — передаёт запрос дальше.

Рекомендуемый порядок middleware:

```text
CookieMiddleware (при использовании cookies)
  -> SessionMiddleware
  -> AuthMiddleware
  -> TwoFactorChallengeMiddleware (только для маршрута ввода 2FA-кода)
  -> RequireAuthMiddleware / обработчик
```

`SessionMiddleware` обязан выполняться до `TwoFactorLoginService`: и `SessionGuard`, и `SessionTwoFactorChallengeStore` берут `Session` из атрибута запроса.

## Опции

`TwoFactorOptions` (readonly, валидация в конструкторе):

| Параметр | По умолчанию | Описание |
|---|---|---|
| `issuer` | `'Renesans'` | имя издателя в otpauth URI (не пустое) |
| `digits` | `6` | длина TOTP-кода (6..8) |
| `period` | `30` | период TOTP в секундах (> 0) |
| `algorithm` | `TotpAlgorithm::Sha1` | `Sha1`/`Sha256`/`Sha512` |
| `window` | `1` | окно проверки шагов (`>= 0`) |
| `recoveryCount` | `10` | число recovery-кодов (1..100) |
| `recoveryLength` | `10` | длина recovery-кода (4..128) |
| `recoverySegments` | `2` | число групп, делит `recoveryLength` |
| `challengeTtl` | `300` | TTL challenge в секундах (> 0) |
| `maxAttempts` | `5` | максимум неудачных попыток challenge (> 0) |
| `secretBytes` | `20` | размер генерируемого секрета (16..1024) |
| `clock` | `null` | `?\Closure(): int` для тестируемого времени |
| `allowInMemoryReplayProtection` | `false` | явно разрешить `TwoFactorManager::create()` создавать `InMemoryTimeStepStore`, если `$timeStepStore` не передан (только тесты/один процесс) |
| `maxVerificationAttempts` | `10` | лимит попыток `verify()`/`verifyTotp()`/`verifyRecoveryCode()` за окно (`> 0`) |
| `verificationDecaySeconds` | `60` | окно throttle верификации, секунды (`> 0`) |
| `maxEnrollmentAttempts` | `10` | лимит попыток `confirmEnrollment()` за окно (`> 0`) |
| `enrollmentDecaySeconds` | `60` | окно throttle enrollment, секунды (`> 0`) |
| `recoveryPepper` | `null` | pepper для HMAC `r1$` recovery-хешей (`null` — встроенный дефолт) |

Методы: `now(): int`, `recoveryOptions(): RecoveryCodeOptions`. Неверные значения дают `InvalidArgumentException`. `clock` также можно передать в `Totp`, `TotpManager`, `InMemoryTimeStepStore`, `RedisTimeStepStore`, `RedisTwoFactorStore`, `SessionManager` — используйте один источник времени.

`TwoFactorManager::create(TwoFactorOptions $options, TwoFactorStoreInterface $store, RecoveryCodeStoreInterface $recoveryStore, PasswordHasher $hasher, ?TimeStepStoreInterface $timeStepStore = null, AuditLogInterface|AuditTrail|null $audit = null, ?ThrottleStoreInterface $throttle = null): self` собирает `Totp`, `TotpManager` и `RecoveryCodeManager`. Без общего `$timeStepStore` фабрика fail-closed и бросает `InsecureTimeStepStoreException`: молчаливое создание per-process `InMemoryTimeStepStore` отключено. Для обратной совместимости в тестах или однопроцессном приложении прежнее поведение включается явно: `new TwoFactorOptions(..., allowInMemoryReplayProtection: true)`. Явно переданный `TimeStepStoreInterface` всегда имеет приоритет и работает при любом значении опции. `$throttle` по умолчанию `InMemoryThrottleStore` (только процесс); для нескольких воркеров передайте `RedisThrottleStore` (пакет `renesans/two-factor`) или собственную реализацию `ThrottleStoreInterface`. Полный конструктор: `new TwoFactorManager($options, $twoFactorStore, $recoveryStore, $totpManager, $recoveryCodeManager, $audit, $throttle)`.

**BC-изменение throttle:** `verify()`, `verifyTotp()`, `verifyRecoveryCode()` и `confirmEnrollment()` теперь бросают `TooManyAttemptsException` после превышения лимита (`maxVerificationAttempts`/`maxEnrollmentAttempts`), а не возвращают `false`; успешная проверка сбрасывает счётчик.

## Исключения

Все наследуют `Renesans\TwoFactor\TwoFactorException extends RuntimeException`:

- `InvalidCodeException` — невалидный код приложения;
- `TwoFactorNotEnabledException` — попытка начать 2FA-вход/операцию для пользователя без включённой 2FA;
- `ChallengeExpiredException` — истёк TTL challenge (challenge очищен);
- `TooManyAttemptsException` — превышен лимит попыток (challenge очищен или сработал throttle `verify*()`/`confirmEnrollment()`);
- `RecoveryCodeException` — ошибки recovery-кодов и повреждённые данные `RedisRecoveryCodeStore`;
- `InsecureTimeStepStoreException` — `TwoFactorManager::create()` вызван без общего `TimeStepStoreInterface` и без явного `allowInMemoryReplayProtection: true`.

Ошибки аргументов (пустой userId, неверные digits/period/secret, некорректный base32, невалидные опции) бросают `InvalidArgumentException`. Неверные пользовательские коды в `verify()` возвращают `false`/`null`, а не исключения.

## Тесты

Покрыты векторы RFC 6238 (SHA1/SHA256/SHA512, 8 цифр, времена 59/1111111109/...), RFC 4226 (HOTP counters 0..9), base32 RFC 4648, окно и replay-защита, форматирование/ведущие нули, provisioning URI, recovery-коды (формат, нормализация, consume, повторное использование, regenerate), хранилища, enrollment/confirm/disable/verify, challenge TTL/попытки/Session, `TwoFactorLoginService` с реальными `AuthManager`/`InMemoryUserProvider`/`SessionManager`, middleware и валидация опций.

Дополнительно покрыты:

- fail-closed `TwoFactorManager::create()` без `TimeStepStoreInterface` и явный opt-in `allowInMemoryReplayProtection: true` для in-memory replay-защиты;
- сквозной `attempt()` flow (`failed`, немедленный логин без 2FA с remember-cookie, pending challenge без аутентификации, verify TOTP/recovery-кода, лимит попыток, истёкший challenge, verify до `attempt`, повторный verify, работа через `SessionMiddleware`);
- `RedisTwoFactorStore` unit-тестами на in-memory backend (шифрование at rest/AAD/неверный ключ/отсутствие callbacks/отсутствие plaintext, префиксы, атомарный `enable`, повреждённые данные); Redis-интеграционные тесты (`RedisTwoFactorFlowTest`, `RedisRecoveryCodeStoreTest`, `RedisTimeStepStoreTest`) требуют реальный Redis (`redis` из `docker-compose.yml`) и пропускаются, если он недоступен: полный login flow, одноразовость и атомарный consume recovery-кодов, TTL/expiry-индекс и конкурентный reserve шага.

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite TwoFactor
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/two-factor
```
