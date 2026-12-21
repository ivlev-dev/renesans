# Аутентификация, авторизация, API-токены и rate limiting

Пакеты: [`renesans/password`](../../packages/password/README.md),
[`renesans/jwt`](../../packages/jwt/README.md),
[`renesans/auth`](../../packages/auth/README.md),
[`renesans/rate-limit`](../../packages/rate-limit/README.md),
[`renesans/auth-storage`](../../packages/auth-storage/README.md).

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
`PasswordPolicy::bcryptCompatible()` ограничивает пароль 72 байтами.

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
`JwtOptions`/`JwtValidationOptions`. `JwtGuard` stateless: `login()` и `logout()` бросают
`AuthenticationException`; `ttl = 0`/`null` при выпуске создаёт токен без `exp`, который затем не
пройдёт `validate()` при настройках по умолчанию.

## Gate, роли и политики

```php
<?php

declare(strict_types=1);

use Renesans\Auth\Gate;
use Renesans\Auth\UserInterface;

$gate = new Gate();
$gate->define(
    'posts.update',
    static fn (UserInterface $user, string $postId = ''): bool => $user->getAuthIdentifier() === 'user-1',
);
$gate->policy(Post::class, new PostPolicy());

$allowed = $gate->allows($user, 'posts.update', 'post-1');
$gate->authorize($user, 'posts.update', 'post-1');
```

`AuthContext` доступен в атрибуте запроса `AuthContext::class` и предоставляет `user()`, `id()`,
`guard()`, `viaRemember()`, `hasRole()`, `hasPermission()`, `can()`, `cannot()`, `authorize()`.
`RequireAuthMiddleware` возвращает `401`, `RequireRoleMiddleware` и `RequireAbilityMiddleware` — `401`
для гостя и `403` при нехватке прав; можно передать кастомные ответы/callback.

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
аутентификации токен ротируется, при истечении/неизвестном пользователе возвращается удаляющая cookie,
при неверном валидаторе токен не удаляется (защита от DoS). Для production есть
`RedisRememberTokenStore`.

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
прав пользователя. Реализации хранилищ: `InMemoryApiTokenStore`, `RedisApiTokenStore`,
`DatabaseApiTokenStore` (из `renesans/auth-storage`).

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

Токены одноразовые, хранятся только SHA-256 хеши, для production есть Redis- и Database-реализации.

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
`RedisRateLimitStore` (атомарные Lua-скрипты), `DatabaseRateLimitStore` (CAS в SQL).
`RateLimitMiddleware` возвращает `429` + `Retry-After` и заголовки `RateLimit-*`, поддерживает
несколько правил, `ClientIpKeyResolver` (с явным списком доверенных прокси), `UserOrIpKeyResolver`
и кастомные резолверы/обработчики `onExceeded`.

## 2FA и passkeys в потоке входа

Второй фактор и passkeys подключаются к тому же `AuthManager` без дублирования логики сессий и
remember-me:

```php
<?php

declare(strict_types=1);

use Renesans\Auth\PasskeyLoginService;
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
ротацией сессии. `PasskeyLoginService` проверяет challenge, привязку credential к пользователю,
clone detection по `signCount` и после успешной аутентификации вызывает `AuthManager::login()`.
Для распределённого развёртывания используйте `RedisTwoFactorStore`, `RedisRecoveryCodeStore`,
`RedisTimeStepStore`, `RedisCredentialStore`, `RedisChallengeStore` или SQL-хранилища
`renesans/auth-storage`. После успешного входа/2FA/passkeys ротируйте сессию и CSRF-токен
(`CsrfMiddleware::rotate()`), см. [Сессии, cookies и CSRF](sessions-cookies-csrf.md).

## Security-заголовки, доверенные прокси и fuzz-тесты

`renesans/security` закрывает HTTP-усиление и корректное определение клиента за reverse proxy:

```php
<?php

declare(strict_types=1);

use Renesans\Security\ClientIpRateLimitKeyResolver;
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
Подробнее — в [`packages/security/README.md`](../../packages/security/README.md).

## Хранилища для production

`renesans/auth-storage` предоставляет SQL-схему `AuthSchema` (SQLite/PostgreSQL/MySQL) и реализации
`DatabaseRememberTokenStore`, `DatabaseApiTokenStore`, `DatabasePasswordResetStore`,
`DatabaseEmailVerificationStore`, `DatabaseRateLimitStore`, а также хранилища для
OAuth2/OIDC/WebAuthn/2FA с атомарными consume/revoke-family/CAS. Redis-варианты из `auth`,
`session`, `rate-limit`, `oauth2-server`, `oauth2-client`, `oidc`, `webauthn` и `two-factor`
взаимозаменяемы с SQL/in-memory (device/PAR/DPoP replay-хранилища доступны в Redis и in-memory
вариантах); при нескольких воркерах используйте общие Redis/SQL-хранилища. Подробнее — в
[`packages/auth-storage/README.md`](../../packages/auth-storage/README.md).

## Skeleton: готовый auth API

В [`skeleton/`](../../skeleton/README.md) собран рабочий JSON API на SQLite (`users` +
таблицы `renesans/auth-storage` с префиксом `app_`) с middleware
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
`skeleton/.env.example` (`APP_*`, `DB_*`, `SESSION_*`, `AUTH_*`, `WEBAUTHN_*`, `MAIL_*`). Письма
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
  автоматически. Пустые permissions API-токена по-прежнему означают deny-all.

## Audit log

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
  `PasskeyLoginService` (+`removePasskey()`), `TwoFactorManager`, RBAC-мутации.
- Пример: `$audit = new InMemoryAuditLog(); $manager = new AuthManager(..., audit: $audit);`
  В production подключайте `PsrAuditLogger` или `CallableAuditLog` в ваше хранилище/лог-систему.
