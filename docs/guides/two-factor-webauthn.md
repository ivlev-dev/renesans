# Двухфакторная аутентификация и WebAuthn/passkeys

Пакеты: [`renesans/two-factor`](../../packages/two-factor/README.md),
[`renesans/webauthn`](../../packages/webauthn/README.md),
[`renesans/auth-passkeys`](../../packages/auth-passkeys/README.md),
[`renesans/auth-storage-two-factor`](../../packages/auth-storage-two-factor/README.md),
[`renesans/auth-storage-webauthn`](../../packages/auth-storage-webauthn/README.md). Интеграция с
`renesans/auth` описана в [`packages/auth/README.md`](../../packages/auth/README.md).

## 2FA: TOTP/HOTP, recovery-коды и challenge-flow

```php
<?php

declare(strict_types=1);

use Renesans\Auth\AuthManager;
use Renesans\Auth\InMemoryRememberTokenStore;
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
$options = new TwoFactorOptions(issuer: 'Renesans', digits: 6, period: 30);

$twoFactorStore = new InMemoryTwoFactorStore();
$recoveryCodeManager = new RecoveryCodeManager($hasher, $options->recoveryOptions());
$recoveryStore = new InMemoryRecoveryCodeStore($recoveryCodeManager);
$timeStepStore = new InMemoryTimeStepStore($options->clock);
$twoFactor = TwoFactorManager::create($options, $twoFactorStore, $recoveryStore, $hasher, $timeStepStore);

$provider = new InMemoryUserProvider();
$rememberMe = new RememberMeManager(
    new InMemoryRememberTokenStore(),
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
$loginService = new TwoFactorLoginService(
    $twoFactor,
    $challenges,
    new PasswordAuthenticator($provider, $hasher),
    $auth,
);
```

### Enrollment

```php
$enrollment = $twoFactor->beginEnrollment('user-1', 'alice@example.com');

$uri = $enrollment->uri;
$recoveryCodes = $enrollment->recoveryCodes;

$confirmed = $twoFactor->confirmEnrollment('user-1', $code);
$enabled = $twoFactor->status('user-1');

$twoFactor->cancelEnrollment('user-1');
$pending = $twoFactor->hasPendingEnrollment('user-1');
```

`beginEnrollment()` не включает 2FA: сначала пользователь подтверждает TOTP-код через
`confirmEnrollment()`. Recovery-коды показываются один раз, в хранилище попадают только хеши.

### Проверка и отключение

```php
$validTotp = $twoFactor->verify('user-1', '123456');
$validRecovery = $twoFactor->verify('user-1', 'ABCDE-FGHJK');

$totp = new Renesans\TwoFactor\Totp(clock: static fn (): int => time());
$secret = $totp->generateSecret(20);
$code = $totp->codeAt($secret);
$ok = $totp->verify($secret, $code, window: 1, matchedStep: $matchedStep);

$regenerated = $twoFactor->regenerateRecoveryCodes('user-1');
$remaining = $twoFactor->remainingRecoveryCodes('user-1');
$disabled = $twoFactor->disable('user-1', '123456');
```

`Totp` поддерживает SHA1/SHA256/SHA512, 6–8 цифр, окно `[-window, +window]` и constant-time
сравнение. `Hotp` дополнительно умеет `resync()`. `TotpManager`/`TotpService` формируют
`otpauth://` URI и защищают от replay через `TimeStepStoreInterface`.

`TwoFactorManager::create()` fail-closed: без явно переданного `$timeStepStore` он бросает
`InsecureTimeStepStoreException` (молчаливое создание per-process `InMemoryTimeStepStore`
отключено). В тестах/однопроцессном приложении прежнее поведение включается явно:
`new TwoFactorOptions(..., allowInMemoryReplayProtection: true)`. В production передавайте общий
`RedisTimeStepStore`/`DatabaseTimeStepStore` — иначе одноразовый TOTP-код может быть принят
повторно в другом воркере в пределах шага.

### Вход с 2FA

```php
$result = $loginService->attempt($request, [
    'email' => $email,
    'password' => $password,
], remember: $remember);

if ($result->isFailed()) {
    $response = new Renesans\Http\Message\Response(401);
} elseif ($result->isAuthenticated()) {
    $user = $result->user;
} elseif ($result->isChallengeRequired()) {
    $challenge = $result->challenge;
}
```

После подтверждения кода маршрут защищается `TwoFactorChallengeMiddleware`:

```php
try {
    $loggedIn = $loginService->verifyCode($request, $codeInput, $auth, $provider);
} catch (Renesans\TwoFactor\ChallengeExpiredException | Renesans\TwoFactor\TooManyAttemptsException) {
    $loggedIn = null;
}
```

`TwoFactorLoginService::attempt()` проверяет пароль через `PasswordAuthenticator::validate()` и не
вызывает `AuthManager::login()` при включённой 2FA — создаётся challenge в сессии с TTL и лимитом
попыток. `verifyCode()` при успехе логинит пользователя (с remember-me и ротацией сессии) и очищает
challenge. Для распределённого развёртывания используйте `RedisTwoFactorStore`,
`RedisRecoveryCodeStore`, `RedisTimeStepStore` или SQL-хранилища `DatabaseTwoFactorStore`,
`DatabaseRecoveryCodeStore`, `DatabaseTimeStepStore` из `renesans/auth-storage-two-factor`
(namespace `Renesans\AuthStorage\TwoFactor`, старые FQCN — BC-алиасы). Активный и pending
TOTP-секреты шифруются at rest через callbacks `encrypt($plaintext, $aad)`/`decrypt($ciphertext,
$aad)` с AAD = `userId` + поле (`SecretCipher`); без callbacks операции с секретами fail-closed
(`TwoFactorException`), plaintext/base64 не пишутся. Старые base64-секреты не читаются — нужен
повторный enrollment/миграция. В `skeleton` callbacks построены на `Encrypter` из `APP_KEY` (≥32
символа; без `APP_KEY` 2FA fail-closed).

## WebAuthn / passkeys

```php
<?php

declare(strict_types=1);

use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;

$options = new WebAuthnOptions(
    rpId: 'example.com',
    rpName: 'Example',
    allowedOrigins: ['https://example.com', 'http://localhost:5173'],
    timeout: 60000,
    attestation: 'none',
    userVerification: 'preferred',
    residentKey: 'preferred',
);

$manager = new WebAuthnManager(
    $options,
    new InMemoryCredentialStore(),
    new InMemoryChallengeStore(),
);

$registration = $manager->beginRegistration('user-42', 'alice', 'Alice');
$optionsJson = $registration->toJson();

$credential = $manager->finishRegistrationFromJson($payloadFromBrowser);

$authentication = $manager->beginAuthentication('user-42');
$authOptionsJson = $authentication->toJson();

$result = $manager->finishAuthenticationFromJson($authPayloadFromBrowser);
$userId = $result->userId;
$newSignCount = $result->newSignCount;
```

`WebAuthnManager` реализует WebAuthn Level 2/3 без внешних зависимостей: CBOR/COSE
(ES256/384/512, EdDSA, RS256/384/512), attestation `none`/`packed`, проверку `clientDataJSON`,
`authenticatorData`, origin, rpIdHash, UP/UV, discovered passkeys (`allowCredentials = []`),
`userHandle` и clone detection по `signCount`. Challenge одноразовый и расходуется до проверки полей.

### Интеграция с AuthManager

```php
<?php

declare(strict_types=1);

use Renesans\Auth\Passkeys\PasskeyLoginService;

$passkeys = new PasskeyLoginService($manager, $provider, $auth);

$registration = $passkeys->beginRegistration('user-1', 'alice', 'Alice');
$registered = $passkeys->finishRegistrationFromJson($registrationPayload);

$authentication = $passkeys->beginAuthentication(null);
$result = $passkeys->finishAuthenticationFromJson($request, $authenticationPayload, remember: true);
```

`PasskeyLoginService` (пакет `renesans/auth-passkeys`, namespace `Renesans\Auth\Passkeys`;
BC-алиас `Renesans\Auth\PasskeyLoginService` сохранён) проверяет существование пользователя,
привязывает credential к userId из challenge, а после успешной аутентификации вызывает
`AuthManager::login()` и возвращает `PasskeyAuthenticationResult` (`credential`, `user`,
`remember`).

### Безопасность в production

- `InMemory*` хранилища подходят только для тестов и однопроцессных сценариев; используйте
  `RedisChallengeStore`/`RedisCredentialStore` или `DatabaseChallengeStore`/`DatabaseCredentialStore`
  из `renesans/auth-storage-webauthn` (SQLite/PostgreSQL/MySQL через `AuthSchema`), а для
  replay-защиты TOTP — общий `RedisTimeStepStore`/`DatabaseTimeStepStore` из
  `renesans/auth-storage-two-factor` (без него `TwoFactorManager::create()` fail-closed;
  `allowInMemoryReplayProtection: true` — только тесты/один процесс).
- Хранилища 2FA из `renesans/auth-storage-two-factor` требуют callbacks шифрования для операций с
  секретами; recovery-коды хранятся только как хеши `PasswordHasher` (Argon2id в production).
- Для `packed` attestation с `x5c` передайте в `WebAuthnManager` callback проверки цепочки
  сертификатов: без него принимается любой валидный X.509 leaf с корректной подписью.
- `rpId` передаётся в ASCII/punycode, без схемы, порта и пути; `allowedOrigins` нормализуются и
  сравниваются строго.
- Секреты 2FA и recovery-коды нельзя логировать; используйте общий источник времени (`clock`) для
  `WebAuthnOptions`, `TwoFactorOptions` и хранилищ.

См. также [`packages/two-factor/README.md`](../../packages/two-factor/README.md) и
[`packages/webauthn/README.md`](../../packages/webauthn/README.md).
