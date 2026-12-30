# Аутентификация, авторизация, API-токены и rate limiting

Пакеты: [`renesans/password`](https://github.com/ivlev-dev/renesans/blob/main/packages/password/README.md),
[`renesans/jwt`](https://github.com/ivlev-dev/renesans/blob/main/packages/jwt/README.md),
[`renesans/auth`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth/README.md),
[`renesans/auth-contracts`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-contracts/README.md),
[`renesans/auth-rbac`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-rbac/README.md),
[`renesans/auth-audit`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-audit/README.md),
[`renesans/auth-passkeys`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-passkeys/README.md),
[`renesans/rate-limit`](https://github.com/ivlev-dev/renesans/blob/main/packages/rate-limit/README.md),
[`renesans/auth-storage`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage/README.md) (ядро схемы) и SQL-адаптеры
`renesans/auth-storage-*`. `renesans/auth` подключает `auth-contracts` и `auth-rbac` транзитивно;
контракты (`UserInterface`, `AuthException`, `AuthorizationException`) живут в
`Renesans\Auth\Contracts\*`, `Gate`/RBAC — в `Renesans\Auth\Rbac\*` (BC-алиасы старых FQCN
`Renesans\Auth\*` сохранены).

## Пароли

```php
<?php

declare(strict_types=1);

use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Password\PasswordPolicy;

$hasher = new PasswordHasher();
$hash = $hasher->hash('Str0ng!Passw0rd');

$valid = $hasher->verify('Str0ng!Passw0rd', $hash);
$newHash = $hasher->verifyAndRehash('Str0ng!Passw0rd', $hash);
$needsRehash = $hasher->needsRehash($hash);

$dummy = $hasher->precomputeDummyHash();
if ($user === null) {
    $hasher->verifyDummy($password);
}

$policy = new PasswordPolicy();
$result = $policy->validate('Str0ng!Passw0rd');
if (!$result->isValid()) {
    $errors = $result->getErrors();
}

$legacy = new PasswordHasher(new PasswordHasherOptions(
    algorithm: \Renesans\Password\PasswordAlgorithm::Bcrypt,
    bcryptCost: 12,
));
```

`PasswordHasher` по умолчанию использует Argon2id (64 MiB, 4 прохода, 2 потока), поддерживает
Argon2i/bcrypt legacy, `verifyAndRehash()`, `info()`, `verifyDummy()` (защита от timing-атак).
`PasswordAlgorithm::isAvailable()` проверяет алгоритм в текущей сборке PHP (тесты Argon2i
пропускаются, если он недоступен), `PasswordAlgorithm::default()` — `Argon2id`.
Для bcrypt `PasswordHasher::hash()` бросает `PasswordException` на пароль длиннее 72 байт
(в PHP 8.6 `password_hash` больше не усекает длинные пароли молча); политика подбирается под
hasher: `PasswordPolicy::forHasher($hasher)` / `fromHasherOptions($options)` (для bcrypt —
`maxBytes: 72`), `PasswordPolicy::bcryptCompatible()` — явный вариант с лимитом 72 байта,
`PasswordPolicy::defaults()` — без байтового лимита (Argon2id). `PasswordResetManager` по умолчанию
использует `PasswordPolicy::forHasher($hasher)`; прежнюю политику можно передать явно.

## Пользователи, guards и AuthManager

```php
<?php

declare(strict_types=1);

use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\JwtGuard;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RequireAbilityMiddleware;
use Renesans\Auth\RequireAuthMiddleware;
use Renesans\Auth\SessionGuard;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Password\PasswordHasher;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

$hasher = new PasswordHasher();
$provider = new InMemoryUserProvider();
$provider->add(
    new GenericUser(
        'user-1',
        $hasher->hash('Secret123'),
        ['editor'],
        ['posts.update'],
        ['name' => 'Alice', 'email' => 'alice@example.com'],
    ),
    ['email' => 'alice@example.com'],
);

$sessionOptions = new SessionOptions(secure: false, gcProbability: 0);
$sessionMiddleware = new SessionMiddleware(new SessionManager(new InMemorySessionStore(), $sessionOptions));

$jwt = new JwtManager(new HmacKey('change-me'));
$jwtGuard = new JwtGuard($provider, $jwt);

$manager = new AuthManager(
    new SessionGuard($provider),
    new PasswordAuthenticator($provider, $hasher),
    $jwtGuard,
);

$authMiddleware = new AuthMiddleware($manager);
$requireAuth = new RequireAuthMiddleware();
```

Порядок middleware:
`CookieMiddleware -> SessionMiddleware -> AuthMiddleware -> RequireAuthMiddleware / RequireAbilityMiddleware / RequireRoleMiddleware -> handler`.

Вход по паролю и сессии:

```php
$auth = new AuthManager(
    new SessionGuard($provider),
    new PasswordAuthenticator($provider, $hasher),
    $jwtGuard,
);

$user = $auth->attempt($request, ['email' => 'alice@example.com', 'password' => 'Secret123'], remember: true);
$auth->login($request, $user, remember: false);
$auth->logout($request);

$context = $auth->context();
$id = $auth->id();
$can = $auth->can($request, 'posts.update', 'post-1');
```

JWT-режим:

```php
$token = $jwtGuard->issueToken($user, 3600, ['role' => 'editor']);
$claims = $jwt->validate($token)->getClaims();

$userFromToken = $jwtGuard->authenticate(
    $request->withHeader('Authorization', 'Bearer ' . $token),
);
```

`JwtManager` поддерживает HS*/RS*/ES*/EdDSA, `KeySet`, `JwkSet`, проверку `exp`/`nbf`/`iat`/`iss`/`aud`,
`requiredClaims`, `leeway` и отзыв (`InMemoryJwtRevocation`). По умолчанию `exp` при валидации
обязателен (`requireExpiration: true`): подписанный токен без `exp` отклоняется
`InvalidClaimException`; ослабить проверку можно только явным `requireExpiration: false` в
`JwtOptions`/`JwtValidationOptions`. `alg` в заголовке должен быть известным и совпадать с
`JwtOptions::algorithm` (если задан), `none` отклоняется; `typ` проверяется при настроенном
`JwtOptions::typ` (по умолчанию `'JWT'`, `typ: null` отключает проверку). `JwtGuard` stateless:
`login()` и `logout()` бросают `AuthenticationException`; `ttl = 0`/`null` при выпуске создаёт
токен без `exp`, который затем не пройдёт `validate()` при настройках по умолчанию.

## Gate, роли и политики

```php
<?php

declare(strict_types=1);

use Renesans\Auth\Rbac\Gate;
use Renesans\Auth\Contracts\UserInterface;
// BC-алиасы: Renesans\Auth\Gate и Renesans\Auth\UserInterface работают при установленных пакетах

$gate = new Gate();
$gate->define(
    'posts.update',
    static fn (UserInterface $user, string $postId = ''): bool => $user->getAuthIdentifier() === 'user-1',
);
$gate->policy(Post::class, new PostPolicy());

$allowed = $gate->allows($user, 'posts.update', 'post-1');
$gate->authorize($user, 'posts.update', 'post-1');
```

`Gate` и RBAC-классы физически находятся в пакете `renesans/auth-rbac` (namespace
`Renesans\Auth\Rbac`, `Gate` — `Renesans\Auth\Rbac\Gate`; старый `Renesans\Auth\Gate` — BC-алиас),
а `UserInterface`/`AuthException`/`AuthorizationException` — в `renesans/auth-contracts`
(`Renesans\Auth\Contracts\*` с BC-алиасами). `AuthContext` доступен в атрибуте запроса
`AuthContext::class` и предоставляет `user()`, `id()`, `guard()`, `viaRemember()`, `hasRole()`,
`hasPermission()`, `can()`, `cannot()`, `authorize()`.
Ability callback и политика авторитетны: `Gate::allows()` сначала проверяет ограничения API-токена,
затем вызывает callback/политику, и только при их отсутствии — `allowsPermission()` (permissions
пользователя/RBAC больше не короткозамыкают callback/политику). Для API-токена `AuthContext::hasRole($role)`
требует permission `role:<role>` или `*`; `hasPermission()` и `can()` пересекают permissions токена.
`RequireAuthMiddleware` возвращает `401`, `RequireRoleMiddleware` и `RequireAbilityMiddleware` — `401`
для гостя и `403` при нехватке прав; можно передать кастомные ответы/callback.
`SessionGuard::login()`/`logout()` автоматически ротируют сессию и CSRF-токен (см.
[Сессии, cookies и CSRF](sessions-cookies-csrf.md)).

## Remember-me

```php
<?php

declare(strict_types=1);

use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;

$rememberMe = new RememberMeManager(
    new InMemoryRememberTokenStore(),
    $provider,
    new RememberMeOptions(secure: false, lifetime: 2592000),
);
```

Токен состоит из `selector:validator`; в хранилище лежит только `sha256(validator)`. При успешной
аутентификации токен атомарно расходуется и ротируется; использованный selector фиксируется
tombstone'ом (`auth_remember_token_consumed` в SQL, consumed-ключ в Redis/in-memory) на TTL токена.
Повторное предъявление расходованного selector даёт reuse detection: `RememberMeManager` отзывает
все remember-токены пользователя (`deleteForUser`) и возвращает удаляющую cookie; при
истечении/неизвестном пользователе также возвращается удаляющая cookie, при неверном валидаторе
токен не удаляется (защита от DoS). Для production есть `RedisRememberTokenStore` и
`DatabaseRememberTokenStore` (из `renesans/auth-storage-auth`). Для существующих SQL-баз
выполните идемпотентный `AuthSchema::upgrade($connection)`: он создаст
`auth_remember_token_consumed`, новые колонки (`dpop_jkt`, `jwks`, `require_pushed_authorization_requests`,
`email`, `validator_hash`) и индексы/unique-индексы; дубли `user_id` по умолчанию сохраняются с
предупреждением (явная дедупликация — `deduplicateUniqueIndexes: true`).

## API-токены (Personal Access Tokens)

```php
<?php

declare(strict_types=1);

use Renesans\Auth\ApiTokenGuard;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\ApiTokenOptions;
use Renesans\Auth\ApiTokenStoreInterface;
use Renesans\Auth\AuthManager;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\SessionGuard;
use Renesans\Password\PasswordHasher;

$apiTokens = new ApiTokenManager(
    $apiTokenStore,
    new ApiTokenOptions(prefix: 'rnsp_', defaultTtl: 3600 * 24 * 30),
);
$apiGuard = new ApiTokenGuard($apiTokens, $provider);

$issued = $apiTokens->issue('user-1', 'CLI', ['posts.update']);
$plain = $issued->plainToken;

$auth = new AuthManager(
    new SessionGuard($provider),
    new PasswordAuthenticator($provider, $hasher),
    $jwtGuard,
    null,
    null,
    $apiGuard,
);

$verified = $apiTokens->find($plain);
$revoked = $apiTokens->revoke($issued->token->id);
```

Формат plain-токена: `<prefix><selector>.<secret>`, в хранилище — selector и `sha256(plain)`.
Принимается из `Authorization: Bearer rnsp_...` или `X-API-Key: rnsp_...`. Контекст получает
`guard = 'api'`, а `can()`/`RequireAbilityMiddleware` учитывают пересечение permissions токена и
прав пользователя/callback/политик; `hasRole()` для токена требует `role:<role>` или `*`.
`ApiTokenOptions::$defaultTtl` по умолчанию 30 дней (`2592000`), явный `null` — бессрочные токены
(ранее дефолтом был `null`); пустой список permissions запрещает все abilities. Реализации
хранилищ: `InMemoryApiTokenStore`, `RedisApiTokenStore`, `DatabaseApiTokenStore` (из
`renesans/auth-storage-auth`, namespace `Renesans\AuthStorage\Auth`; старые FQCN доступны как
BC-алиасы).

## Password reset и подтверждение email

```php
<?php

declare(strict_types=1);

use Renesans\Auth\EmailVerificationManager;
use Renesans\Auth\InMemoryEmailVerificationStore;
use Renesans\Auth\InMemoryPasswordResetStore;
use Renesans\Auth\PasswordResetManager;
use Renesans\Password\PasswordHasher;

$passwordReset = new PasswordResetManager(
    new InMemoryPasswordResetStore(),
    $provider,
    new PasswordHasher(),
);
$reset = $passwordReset->request('user-1');
$updated = $passwordReset->resetPassword($plainTokenFromRequest, 'NewSecret123');

$emailVerification = new EmailVerificationManager(
    new InMemoryEmailVerificationStore(),
    $provider,
    onVerified: static function ($user): void {
    },
);
$verification = $emailVerification->request('user-1');
$verifiedUser = $emailVerification->verify($plainTokenFromLink);
```

Токены одноразовые, хранятся только SHA-256 хеши, для production есть Redis- и Database-реализации
(`renesans/auth-storage-auth`). `PasswordResetManager::request()` и
`EmailVerificationManager::request()` для известного и неизвестного пользователя выполняют
одинаковую последовательность крипто- и store-операций: генерация/hash токена, `save()`, затем
ровно один `deleteByTokenHash()`. Для неизвестного пользователя удаляется временный токен и
пишется аудит `failure`, для известного — удаляется детерминированный несовпадающий probe-hash
(реальный токен остаётся) и пишется аудит `success`; результат возвращается той же формы, поэтому
по ответу и времени нельзя определить существование аккаунта (anti-enumeration).

`EmailVerificationManager::request(string $userId, ?string $email = null)` сохраняет нормализованный
email в токене (или берёт его у `GenericUser`), а `verify(string $plainToken, ?string $expectedEmail = null)`
при наличии сохранённого email сверяет его case-insensitive с `$expectedEmail`/email пользователя;
при смене email возвращает `null` и пишет аудит `email_mismatch`. Legacy-токены с `email = null`
после `AuthSchema::upgrade()` читаются без проверки email; до миграции колонки чтение fail-closed.
`PasswordResetManager` принимает опциональные `$revokers`/`addRevoker(callable)` — callbacks
`(string $userId): void`, вызываемые после успешной смены пароля (отзыв сессий/токенов); по
умолчанию их нет. Политика по умолчанию — `PasswordPolicy::forHasher($hasher)` (bcrypt → 72 байта);
`PasswordHasher::hash()` для bcrypt бросает `PasswordException` на пароль >72 байт.

## Rate limiting

```php
<?php

declare(strict_types=1);

use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimiter;

$limiter = new RateLimiter(new InMemoryRateLimitStore());
$result = $limiter->attempt(
    'login:203.0.113.5',
    maxAttempts: 5,
    decaySeconds: 60,
    algorithm: RateLimitAlgorithm::SlidingWindow,
);
$limited = $result->isLimited();
$headers = $result->headers();

$middleware = new RateLimitMiddleware(
    $limiter,
    new RateLimitRule('login', 5, 60, RateLimitAlgorithm::SlidingWindow),
);
```

Алгоритмы: `FixedWindow`, `SlidingWindow`, `TokenBucket`; хранилища: `InMemoryRateLimitStore`,
`RedisRateLimitStore` (атомарные Lua-скрипты), `DatabaseRateLimitStore` (CAS в SQL, пакет
`renesans/auth-storage-rate-limit`). `RateLimitMiddleware` возвращает `429` + `Retry-After` и
заголовки `RateLimit-*`, поддерживает несколько правил. Резолверы ключей:
`ClientIpRateLimitKeyResolver` (живёт в `Renesans\RateLimit`; BC-алиас старого
`Renesans\Security\ClientIpRateLimitKeyResolver` сохранён, с явным списком доверенных
прокси/`ClientIpResolver`), `UserOrIpKeyResolver` и кастомные резолверы/обработчики `onExceeded`.
`RateLimitServiceProvider` в production запрещает неявный `memory`-store (fail-closed):
задайте общий `rate_limit.store` (`redis`/`database`/`service`) или явный opt-in
`rate_limit.allow_implicit_memory => true` (счётчики в памяти процесса не ограничивают
брутфорс между воркерами); явный `store => 'memory'` работает без флага.

## 2FA и passkeys в потоке входа

Второй фактор и passkeys подключаются к тому же `AuthManager` без дублирования логики сессий и
remember-me:

```php
<?php

declare(strict_types=1);

use Renesans\Auth\Passkeys\PasskeyLoginService;
use Renesans\TwoFactor\TwoFactorLoginService;

$twoFactorLogin = new TwoFactorLoginService($twoFactor, $challenges, $passwordAuthenticator, $auth);
$result = $twoFactorLogin->attempt($request, ['email' => $email, 'password' => $password], remember: true);

if ($result->isChallengeRequired()) {
    $loggedIn = $twoFactorLogin->verifyCode($request, $code, $auth, $provider);
} elseif ($result->isAuthenticated()) {
    $user = $result->user;
}

$passkeys = new PasskeyLoginService($webAuthn, $provider, $auth);
$registration = $passkeys->beginRegistration('user-1', 'alice', 'Alice');
$authStart = $passkeys->beginAuthentication(null);
$passkeyResult = $passkeys->finishAuthenticationFromJson($request, $browserPayload, remember: true);
```

`TwoFactorLoginService::attempt()` не вызывает `AuthManager::login()` при включённом втором факторе —
создаётся challenge в сессии с TTL и лимитом попыток, `verifyCode()` завершает вход с remember-me и
ротацией сессии. `Renesans\Auth\Passkeys\PasskeyLoginService` (пакет `renesans/auth-passkeys`;
BC-алиас `Renesans\Auth\PasskeyLoginService`) проверяет challenge, привязку credential к
пользователю, clone detection по `signCount` и после успешной аутентификации вызывает
`AuthManager::login()`.
Для распределённого развёртывания используйте `RedisTwoFactorStore`, `RedisRecoveryCodeStore`,
`RedisTimeStepStore`, `RedisCredentialStore`, `RedisChallengeStore` или SQL-хранилища
`renesans/auth-storage-two-factor`/`renesans/auth-storage-webauthn` (`DatabaseTwoFactorStore`,
`DatabaseRecoveryCodeStore`, `DatabaseTimeStepStore`, `DatabaseCredentialStore`,
`DatabaseChallengeStore`). `TwoFactorManager::create()` без переданного `$timeStepStore`
бросает `InsecureTimeStepStoreException` (in-memory replay-защита — только явный opt-in
`TwoFactorOptions(allowInMemoryReplayProtection: true)` для тестов/одного процесса).
Активный и pending TOTP-секреты шифруются at rest callbacks
`encrypt`/`decrypt` с AAD `userId + field`; без callbacks хранилища fail-closed (`TwoFactorException`),
старые base64-секреты не читаются (нужен re-enrollment). В `skeleton` callbacks построены на
`Encrypter` из `APP_KEY` (≥32 символа; без ключа 2FA fail-closed). `SessionGuard::login()`/`logout()`
ротируют сессию и CSRF-токен автоматически; для custom 2FA/passkeys flow без `SessionGuard::login()`
ротируйте явно (`CsrfMiddleware::rotate()`), см. [Сессии, cookies и CSRF](sessions-cookies-csrf.md).

## Security-заголовки, доверенные прокси и fuzz-тесты

`renesans/security` закрывает HTTP-усиление и корректное определение клиента за reverse proxy:

```php
<?php

declare(strict_types=1);

use Renesans\RateLimit\ClientIpRateLimitKeyResolver;
use Renesans\Security\ClientIpResolver;
use Renesans\Security\CspBuilder;
use Renesans\Security\PermissionsPolicy;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\SecurityHeadersOptions;
use Renesans\Security\TrustedProxies;

$ipResolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8', '2001:db8::/32']));
$keyResolver = new ClientIpRateLimitKeyResolver($ipResolver);
$headers = new SecurityHeadersMiddleware(new SecurityHeadersOptions(
    csp: CspBuilder::strict(),
    cspNonceDirectives: ['script-src', 'style-src'],
    permissionsPolicy: (new PermissionsPolicy())->feature('camera')->feature('geolocation', ['self']),
    hstsPreload: true,
), $ipResolver);
```

`SecurityHeadersMiddleware` добавляет `Content-Security-Policy` (включая nonce в атрибутах запроса
`CspNonce::class`/`ContentSecurityPolicy::class`), `Permissions-Policy`, HSTS только для HTTPS или
доверенного прокси, `X-Frame-Options`, `Referrer-Policy`, COOP/COEP/CORP и удаляет `Server`/
`X-Powered-By`, не перезаписывая явные заголовки handler-а без `overrideExisting: true`.
`TrustedProxies`/`ClientIpResolver` разбирают `Forwarded` и `X-Forwarded-*` справа налево только от
доверенных адресов и отбрасывают spoofing; `ForwardedHeader::parse()`/`tryParse()` строго
валидируют заголовок. `ClientIpRateLimitKeyResolver` и `UserOrIpKeyResolver` подключаются к
`RateLimitMiddleware`, а `AccessLogMiddleware` из `renesans/observability` использует те же
`trustedProxies`.

Пакет содержит детерминированные fuzz/conformance-тесты парсеров (`CookieParser`, `Uri`,
`CborDecoder`/`CoseKey`, base64url, `ForwardedHeader`, CSP/PermissionsPolicy, заголовки
`ServerRequest`) и проверки отсутствия warnings/неожиданных исключений; `renesans/oauth2-server`
дополняет их `FuzzSecurityTest` для form/query, PKCE, JWT/JWKS, DPoP/JAR и AuthorizationEndpoint.
Подробнее — в [`packages/security/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/security/README.md).

## Хранилища для production

`renesans/auth-storage` — ядро (`AuthSchema`, `TableNames`, `Dialect`, `AbstractDatabaseStore`),
которое создаёт идемпотентную SQL-схему для SQLite/PostgreSQL/MySQL (включая
`auth_remember_token_consumed`). Доменные SQL-адаптеры вынесены в отдельные пакеты с BC-алиасами
старых FQCN `Renesans\AuthStorage\Database*`: `auth-storage-auth` (`DatabaseRememberTokenStore`,
`DatabaseApiTokenStore`, `DatabasePasswordResetStore`, `DatabaseEmailVerificationStore`),
`auth-storage-rate-limit`, `auth-storage-oauth2-server`, `auth-storage-oauth2-client`,
`auth-storage-oidc`, `auth-storage-two-factor` (TOTP-секреты шифруются at rest callbacks/AAD,
fail-closed), `auth-storage-webauthn`. Redis-варианты из `auth`, `session`, `rate-limit`,
`oauth2-server`, `oauth2-client`, `oidc`, `webauthn` и `two-factor` взаимозаменяемы с
SQL/in-memory (device/PAR/DPoP replay-хранилища доступны в Redis и in-memory вариантах); при
нескольких воркерах используйте общие Redis/SQL-хранилища. Подробнее — в
[`packages/auth-storage/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage/README.md).

## Skeleton: готовый auth API

В [`skeleton/`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md) собран рабочий JSON API на SQLite (`users` +
таблицы схемы `renesans/auth-storage` с префиксом `app_`) с middleware
`RequestId -> SecurityHeaders -> Session -> RateLimit -> Auth -> Csrf`:

| Группа | Эндпоинты |
|--------|-----------|
| Служебные | `GET /health`, `GET /health/live`, `GET /health/ready`, `GET /auth/csrf` |
| Аккаунт | `POST /auth/register`, `POST /auth/login`, `POST /auth/logout`, `GET /auth/me`, `POST /auth/forgot-password`, `POST /auth/reset-password`, `POST /auth/verify-email` |
| 2FA | `POST /auth/2fa/enroll`, `POST /auth/2fa/confirm`, `POST /auth/2fa/disable`, `POST /auth/two-factor/verify` |
| Passkeys | `POST /auth/passkeys/register/options`, `/register/verify`, `/login/options`, `/login/verify` |
| API-токены | `POST /api-tokens`, `GET /api-tokens`, `DELETE /api-tokens/{id}`, `GET /api/me` |

Небезопасные запросы требуют CSRF-токен (`X-CSRF-Token` или `_token`) и cookie сессии; API-клиенты
используют `Authorization: Bearer rnsp_...` или `X-API-Key` на `/api/me`. Настройки паролей, TTL
токенов, 2FA, WebAuthn, сессий и лимитов лежат в `config/auth.php`/`config/session.php` и
`skeleton/.env.example` (`APP_*`, `APP_KEY` — обязателен для шифрования TOTP-секретов 2FA, `DB_*`,
`SESSION_*`, `AUTH_*`, `WEBAUTHN_*`, `MAIL_*`). Письма
подтверждения email и сброса пароля отправляет `App\Service\AccountMailer` через `renesans/mailer`:
безопасный дефолт — `smtp` в production и `memory` в остальных окружениях (`MemoryTransport` для
тестов/dev), также доступны `null` (`NullTransport`) и `log` (`LogTransport`, только локальная
отладка: пишет тело письма с токеном). SMTP настраивается через
`MAIL_HOST`/`MAIL_PORT`/`MAIL_USERNAME`/`MAIL_PASSWORD`/`MAIL_ENCRYPTION`/`MAIL_TIMEOUT`.
Запуск dev-режима и миграций:

```bash
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console serve
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

См. также [2FA и WebAuthn/passkeys](two-factor-webauthn.md), [OAuth2/OIDC](oauth2-oidc.md),
[Dev-режим](dev-mode.md).

## Реестр guard'ов и кастомные guard'ы

- `GuardRegistry` — упорядоченный набор именованных `GuardInterface` (`register`, `remove`,
  `has`, `get`, `getOrFail`, `all`, `names`, `count`); имя: `[A-Za-z0-9][A-Za-z0-9_.:-]*`.
- `AuthManager` по умолчанию собирает цепочку `jwt → session → api → remember`
  (`RememberMeGuard` как адаптер `RememberMeManager`); порядок/состав можно задать
  `guards: new GuardRegistry([...])`. Методы: `authenticate($request, ?string $guard = null)`,
  `authenticateUsing($request, string $guard)`, `authenticateChain($request, list<string>)`,
  `guards()`, `guard(string $name)`. Прежние `AuthContext::guard()` (`jwt`, `session`, `api`,
  remember → `session` + `viaRemember=true`) сохранены.

## RBAC: роли, права, иерархия и БД

> RBAC вынесен в пакет `renesans/auth-rbac` (namespace `Renesans\Auth\Rbac`, `Gate` —
> `Renesans\Auth\Rbac\Gate`; BC-алиас `Renesans\Auth\Gate`). `renesans/auth` зависит от него
> транзитивно; контракты пользователя/исключений — в `renesans/auth-contracts`.

- Контракты `AccessControlRegistryInterface`, `MutableAccessControlRegistryInterface`,
  `RevisionAwareAccessControlRegistryInterface`; `AccessControl` вычисляет результативные
  роли/права с кэшем и инвалидирует его по `revision()`; `PermissionMatcher` поддерживает `*`,
  `posts.*`, `reports.*.daily`.
- `InMemoryAccessControlRegistry` — конфиг `roles` (`parents`/`inherits`, `permissions`) и
  `permissions` (граф импликаций); валидация циклов/неизвестных ролей; аудит мутаций `rbac.*`.
- `DatabaseAccessControlRegistry` (SQLite/PostgreSQL/MySQL) — таблицы ролей, прав,
  `role_permissions`, `role_parents`, `user_roles`, ревизия; `ConnectionAccessControlExecutor`
  принимает объект с `query()`/`execute()`/`transaction()`/`getDriverName()` (подходит
  `ConnectionInterface`/`ConnectionPool`); `RbacSchema::upSql()/downSql()` и `ensureSchema()`.
  В `skeleton` RBAC-таблицы создаются отдельной миграцией.
- Интеграция: `new Gate($registry)`/`$gate->useAccessControl($registry)`,
  `AuthManager(..., accessControl: $registry)`; `AuthContext::hasRole()/hasPermission()`
  делегируют в `Gate`, middleware `RequireRoleMiddleware`/`RequireAbilityMiddleware` работают
  автоматически. Пустые permissions API-токена по-прежнему означают deny-all; `hasRole()` для
  API-токена требует `role:<role>` или `*`; callback/политика авторитетны, `allowsPermission()`
  используется только как fallback.

## Audit log

Пакет [`renesans/auth-audit`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-audit/README.md), namespace
`Renesans\Auth\Audit` (перенесён из `renesans/auth` без изменения namespace).

- `AuditEvent`, `AuditAction`, `AuditOutcome`, `AuditTrail`, `AuditQuery`,
  `AuditLogInterface`/`AuditLogReaderInterface`; реализации `InMemoryAuditLog`,
  `PsrAuditLogger`, `CallableAuditLog` (свой sink/БД), `NullAuditLog`.
- `SensitiveDataMasker` рекурсивно заменяет значения ключей `password/secret/token/
  authorization/cookie/api_key/credential/session_id/otp/...`, `Bearer ...` и JWT на
  `[REDACTED]`; идентификаторы (`user_id`, `token_id`, `new_token_id`, `credential_id`)
  сохраняются.
- Интеграция (опционально, без логгера — no-op): `AuthManager` (`auth.login.success/failed`,
  `auth.logout`, `session.invalidated`), `PasswordAuthenticator` (`password.changed`),
  `PasswordResetManager`, `ApiTokenManager` (`api_token.issued/revoked/revoked_all/rotated`),
  `PasskeyLoginService` из `renesans/auth-passkeys` (+`removePasskey()`), `TwoFactorManager`,
  RBAC-мутации.
- Пример: `$audit = new InMemoryAuditLog(); $manager = new AuthManager(..., audit: $audit);`
  В production подключайте `PsrAuditLogger` или `CallableAuditLog` в ваше хранилище/лог-систему.
