# Архитектура auth-стека

Пакеты: [`renesans/auth`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth/README.md),
[`renesans/auth-contracts`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-contracts/README.md) (общие контракты
`Renesans\Auth\Contracts\*`), [`renesans/auth-rbac`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-rbac/README.md)
(`Renesans\Auth\Rbac\*`: `Gate`, RBAC, `RbacSchema`),
[`renesans/auth-audit`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-audit/README.md),
[`renesans/auth-passkeys`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-passkeys/README.md),
[`renesans/auth-storage`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage/README.md) (ядро схемы) и адаптеры
`renesans/auth-storage-auth`, `-oauth2-server`, `-oauth2-client`, `-oidc`, `-webauthn`,
`-two-factor`, `-rate-limit`,
[`renesans/password`](https://github.com/ivlev-dev/renesans/blob/main/packages/password/README.md),
[`renesans/jwt`](https://github.com/ivlev-dev/renesans/blob/main/packages/jwt/README.md),
[`renesans/cookie`](https://github.com/ivlev-dev/renesans/blob/main/packages/cookie/README.md),
[`renesans/session`](https://github.com/ivlev-dev/renesans/blob/main/packages/session/README.md),
[`renesans/csrf`](https://github.com/ivlev-dev/renesans/blob/main/packages/csrf/README.md),
[`renesans/rate-limit`](https://github.com/ivlev-dev/renesans/blob/main/packages/rate-limit/README.md),
[`renesans/two-factor`](https://github.com/ivlev-dev/renesans/blob/main/packages/two-factor/README.md),
[`renesans/webauthn`](https://github.com/ivlev-dev/renesans/blob/main/packages/webauthn/README.md),
[`renesans/oauth2-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/oauth2-server/README.md),
[`renesans/oauth2-client`](https://github.com/ivlev-dev/renesans/blob/main/packages/oauth2-client/README.md),
[`renesans/oidc`](https://github.com/ivlev-dev/renesans/blob/main/packages/oidc/README.md),
[`renesans/security`](https://github.com/ivlev-dev/renesans/blob/main/packages/security/README.md).

## Компоненты

```mermaid
classDiagram
    class AuthManager {
      +authenticate(request) AuthContext
      +attempt(request, credentials, remember)
      +login(request, user, remember)
      +logout(request)
      +context()
      +can(request, ability, args)
    }
    class SessionGuard {
      +authenticate(request)
      +login(request, user)
      +logout(request)
    }
    class JwtGuard {
      +authenticate(request)
      +issueToken(user, ttl, claims)
    }
    class ApiTokenGuard {
      +authenticate(request)
      +issueToken(...)
    }
    class RememberMeManager {
      +login(request, user)
      +authenticate(request)
      +logout(request)
    }
    class PasswordAuthenticator {
      +validate(credentials)
    }
    class Gate {
      +define(ability, callback)
      +policy(modelClass, policy)
      +allows(user, ability, args)
      +authorize(user, ability, args)
    }
    class Contracts {
      <<interface>> UserInterface
      AuthException
      AuthorizationException
    }
    class AuthContext {
      +user
      +guard
      +viaRemember
      +isAuthenticated()
      +isApiToken()
      +hasRole(role)
      +hasPermission(permission)
      +can(ability, args)
    }
    AuthManager --> SessionGuard
    AuthManager --> JwtGuard
    AuthManager --> ApiTokenGuard
    AuthManager --> RememberMeManager
    AuthManager --> PasswordAuthenticator
    AuthManager --> Gate
    AuthManager --> AuthContext
    AuthContext --> Gate
    AuthManager ..> Contracts : uses
    PasswordAuthenticator --> UserProviderInterface
    SessionGuard --> UserProviderInterface
    JwtGuard --> UserProviderInterface
    ApiTokenGuard --> UserProviderInterface
```

`Gate` и RBAC-классы вынесены в `renesans/auth-rbac` (namespace `Renesans\Auth\Rbac`,
BC-алиас `Renesans\Auth\Gate`), а `UserInterface`/`AuthException`/`AuthorizationException` — в
`renesans/auth-contracts` (`Renesans\Auth\Contracts`, BC-алиасы старых FQCN). `renesans/auth`
подключает оба пакета транзитивно и стал тоньше (≈9523→6343 LOC), сохраняя прежний публичный API.
Диаграмма показывает логический `Gate` из `Renesans\Auth\Rbac\Gate`.

## Порядок middleware

```mermaid
flowchart LR
    Req["Request"] --> Sec["SecurityHeadersMiddleware (outermost)"]
    Sec --> Cookie["CookieMiddleware optional"]
    Cookie --> Session["SessionMiddleware"]
    Session --> Rate["RateLimitMiddleware"]
    Rate --> Auth["AuthMiddleware"]
    Auth --> Require["RequireAuth / RequireRole / RequireAbility"]
    Require --> Csrf["CsrfMiddleware for state-changing routes optional"]
    Csrf --> Handler["Handler"]
    Handler --> Resp["Response + CookieJar Set-Cookie"]
```

`SecurityHeadersMiddleware` рекомендуется ставить внешним слоем, чтобы CSP/HSTS и остальные заголовки
применялись и к ответам `401`/`403`/`429`. `SessionMiddleware` должен идти до `AuthMiddleware`, чтобы
`SessionGuard` и remember-me находили `Session` в атрибутах запроса. `RateLimitMiddleware` ставится
до `AuthMiddleware` и `CsrfMiddleware`, чтобы отклонять превышающие лимит запросы без лишней
аутентификации/проверки CSRF. `AuthMiddleware` гарантирует наличие `CookieJar`, вычисляет
`AuthContext` и кладёт его в атрибут `AuthContext::class`, а после handler применяет jar к ответу.
`CsrfMiddleware` требует `Session` и должен идти после `SessionMiddleware`.

## Поток аутентификации

```mermaid
sequenceDiagram
    participant Client
    participant MW as AuthMiddleware
    participant AM as AuthManager
    participant JWT as JwtGuard
    participant Sess as SessionGuard
    participant API as ApiTokenGuard
    participant RM as RememberMeManager
    participant Gate as Gate

    Client->>MW: request with Authorization / Cookie / Session
    MW->>AM: authenticate(request)
    alt Authorization Bearer present
        AM->>JWT: authenticate(request)
        alt valid JWT
            JWT-->>AM: UserInterface
            AM-->>MW: AuthContext guard=jwt
        else invalid JWT and ApiTokenGuard present
            AM->>API: authenticate(request)
            API-->>AM: UserInterface + token permissions
            AM-->>MW: AuthContext guard=api
        else invalid JWT without API fallback
            AM-->>MW: guest AuthContext guard=jwt
        end
    else no Bearer
        AM->>Sess: authenticate(request)
        alt session user found
            Sess-->>AM: UserInterface
            AM-->>MW: AuthContext guard=session
        else no session
            AM->>API: authenticate(request)
            alt API token valid
                API-->>AM: user + token
                AM-->>MW: AuthContext guard=api
            else no API token
                AM->>RM: authenticate(request)
                alt remember cookie valid
                    RM-->>AM: user + rotated cookie
                    AM->>Sess: login(request, user)
                    AM-->>MW: AuthContext guard=session viaRemember=true
                else no valid remember token
                    AM-->>MW: guest AuthContext
                end
            end
        end
    end
    MW->>Gate: can(ability, args) on demand
    Gate-->>MW: allow / deny
    MW-->>Client: response with AuthContext applied cookies
```

## Вход по паролю и усиление защиты

```mermaid
sequenceDiagram
    participant Client
    participant Handler
    participant Auth as PasswordAuthenticator
    participant Hasher as PasswordHasher
    participant AM as AuthManager
    participant Sess as SessionGuard
    participant RM as RememberMeManager
    participant CSRF as CsrfMiddleware

    Client->>Handler: POST /login email + password + _token
    Handler->>CSRF: validate token
    CSRF-->>Handler: ok
    Handler->>Auth: validate(credentials)
    Auth->>Hasher: verify + verifyDummy + needsRehash
    Hasher-->>Auth: UserInterface or null
    Auth-->>Handler: user or null
    alt valid credentials
        Handler->>AM: login(request, user, remember)
        AM->>Sess: login(request, user)
        Sess->>Sess: session.regenerate()
        opt remember = true
            AM->>RM: login(request, user)
            RM-->>AM: remember cookie selector:validator
        end
        Handler->>CSRF: rotate(request)
        AM-->>Handler: AuthContext
    else invalid
        Handler-->>Client: 401 generic error
    end
```

## Токены и хранилища

- **SessionGuard** хранит `auth.user_id` в `Session`; при login/logout вызывает `regenerate()`.
- **JwtGuard** читает `Authorization: Bearer`, валидирует подпись/claims через `JwtManager`,
  загружает пользователя по `sub`; `issueToken()` добавляет `sub`, `iat`, `exp`, `jti`.
- **ApiTokenGuard** принимает `Authorization: Bearer` и/или `X-API-Key`, формат
  `<prefix><selector>.<secret>`; в хранилище только selector и `sha256(plain)`. `AuthContext`
  для API-токена ограничивает abilities пересечением permissions токена и пользователя/политик.
- **RememberMeManager** ротирует токен при каждом успешном использовании; `validatorHash` —
  `sha256(validator)`, сравнение через `hash_equals()`. `RememberTokenStoreInterface::consume()`
  атомарен: при совпадении токен удаляется, а selector фиксируется tombstone'ом
  (`auth_remember_token_consumed` в SQL, consumed-ключ в Redis/in-memory) на TTL токена. Повторное
  предъявление помеченного selector возвращает `reused($userId)`, после чего `RememberMeManager`
  вызывает `deleteForUser($userId)` (отзыв всех токенов пользователя) и отвечает удаляющей cookie.
- **PasswordResetManager / EmailVerificationManager** выпускают одноразовые токены (в хранилище
  SHA-256), инвалидируют прежние токены пользователя, `consume` атомарен. Оба пути (известный и
  неизвестный пользователь) выполняют одинаковую последовательность: генерация/hash токена,
  `save()`, затем один `deleteByTokenHash()` — для неизвестного удаляется временный токен и
  пишется аудит `failure`, для известного удаляется несовпадающий probe-hash (реальный токен
  остаётся) и пишется аудит `success`; результат той же формы, чтобы не раскрывать существование
  аккаунта по ответу/времени (anti-enumeration).
- **RateLimitMiddleware** применяется до handler для login/API; ключ по умолчанию — `REMOTE_ADDR`,
  доверенные прокси задаются явно, `X-Forwarded-For` без доверия игнорируется.

```mermaid
erDiagram
    USERS ||--o{ AUTH_REMEMBER_TOKENS : has
    USERS ||--o{ AUTH_API_TOKENS : issues
    USERS ||--o{ AUTH_PASSWORD_RESET_TOKENS : requests
    USERS ||--o{ AUTH_EMAIL_VERIFICATION_TOKENS : verifies
    USERS ||--o{ WEBAUTHN_CREDENTIALS : registers
    USERS ||--o{ TWO_FACTOR_USERS : enables
    USERS ||--o{ TWO_FACTOR_RECOVERY_CODES : owns
    WEBAUTHN_CREDENTIALS ||--o{ WEBAUTHN_CHALLENGES : bound_to

    USERS {
      string id PK
      string password_hash
    }
    AUTH_REMEMBER_TOKENS {
      string selector PK
      string user_id FK
      string validator_hash
      bigint expires_at
    }
    AUTH_API_TOKENS {
      string id PK
      string user_id FK
      string token_hash
      text permissions
      bigint expires_at
    }
    AUTH_PASSWORD_RESET_TOKENS {
      string token_hash PK
      string user_id FK
      bigint expires_at
    }
    AUTH_EMAIL_VERIFICATION_TOKENS {
      string token_hash PK
      string user_id FK
      bigint expires_at
    }
    WEBAUTHN_CREDENTIALS {
      string credential_id PK
      string user_id FK
      string public_key_cose
      int sign_count
    }
    WEBAUTHN_CHALLENGES {
      string challenge_hash PK
      string user_id FK
      bigint expires_at
    }
    TWO_FACTOR_USERS {
      string user_id PK
      string secret
      smallint enabled
    }
    TWO_FACTOR_RECOVERY_CODES {
      string user_id PK
      text hashed_codes
    }
```

Production-хранилища реализуют те же интерфейсы, что и in-memory/Redis варианты, и разнесены по
пакетам-адаптерам (ядро `renesans/auth-storage` оставляет `AuthSchema`, `TableNames`, `Dialect`,
`AbstractDatabaseStore` и не зависит от доменных пакетов):

| Пакет-адаптер | Namespace | Классы |
|---------------|-----------|--------|
| `auth-storage-auth` | `Renesans\AuthStorage\Auth` | `DatabaseApiTokenStore`, `DatabaseRememberTokenStore` (tombstones reuse detection), `DatabasePasswordResetStore`, `DatabaseEmailVerificationStore` |
| `auth-storage-oauth2-server` | `Renesans\AuthStorage\OAuth2\Server` | `DatabaseClientStore`, `DatabaseAuthorizationCodeStore`, `DatabaseAccessTokenStore`, `DatabaseRefreshTokenStore` |
| `auth-storage-oauth2-client` | `Renesans\AuthStorage\OAuth2\Client` | `DatabaseAuthorizationStateStore`, `DatabaseTokenStore` |
| `auth-storage-webauthn` | `Renesans\AuthStorage\WebAuthn` | `DatabaseChallengeStore`, `DatabaseCredentialStore` |
| `auth-storage-two-factor` | `Renesans\AuthStorage\TwoFactor` | `DatabaseTwoFactorStore`, `DatabaseRecoveryCodeStore`, `DatabaseTimeStepStore` |
| `auth-storage-oidc` | `Renesans\AuthStorage\Oidc` | `DatabaseOidcAuthorizationStateStore`, `DatabaseDiscoveryCache`, `DatabaseJwksCache` |
| `auth-storage-rate-limit` | `Renesans\AuthStorage\RateLimit` | `DatabaseRateLimitStore` |

Каждый адаптер регистрирует BC-алиасы старых FQCN `Renesans\AuthStorage\Database*` (работают
при установленном адаптере). Device/PAR/DPoP replay-хранилища реализованы в Redis и in-memory
вариантах. Схема создаётся идемпотентно через `AuthSchema::create($connection)` (с опциональным
префиксом таблиц), включает таблицу `auth_remember_token_consumed` и может использоваться в
миграции `renesans/migrations`; для существующих БД с прежней схемой выполните `AuthSchema::upgrade()`
(идемпотентно создаст отсутствующие таблицы/колонки/индексы, дубли `user_id` по умолчанию
сохраняются с warning, явная дедупликация — `deduplicateUniqueIndexes: true`).

## Production-расширения auth-стека

- **Второй фактор и passkeys.** `TwoFactorLoginService::attempt()` не логинит пользователя при
  включённой 2FA, а создаёт session-challenge (TTL и лимит попыток); `verifyCode()` завершает вход
  с remember-me и ротацией сессии. `PasskeyLoginService` объединяет `WebAuthnManager` с
  `AuthManager`, поддерживает discoverable-вход, `remember` и clone detection по `signCount`.
  Challenge/секреты/recovery-коды/time steps хранятся в Redis или SQL, recovery-коды — только
  хеши через `renesans/password`; `TwoFactorManager::create()` без явного `TimeStepStoreInterface`
  fail-closed (`InsecureTimeStepStoreException`), in-memory replay-защита — только explicit
  `allowInMemoryReplayProtection: true` для тестов/одного процесса. Активный и pending TOTP-секреты шифруются at rest в
  `DatabaseTwoFactorStore`/`RedisTwoFactorStore` через callbacks `encrypt`/`decrypt` с AAD
  `userId + field`; без callbacks операции с секретами fail-closed (`TwoFactorException`), а
  старые base64/plaintext-секреты не читаются — требуется повторный enrollment/миграция. В
  `skeleton` callbacks построены на `Encrypter` из `APP_KEY` (≥32 символов; без ключа 2FA
  fail-closed).
- **Password reset и подтверждение email.** `PasswordResetManager` и `EmailVerificationManager`
  выпускают одноразовые токены (в хранилище SHA-256), инвалидируют прежние токены пользователя;
  для известного и неизвестного пользователя выполняется одинаковая последовательность
  `save()` + один `deleteByTokenHash()` (timing/anti-enumeration выравнивание);
  `consume`/`verify` атомарны в Redis (Lua) и SQL (CAS/транзакции), TTL настраивается опциями.
- **API-токены.** `ApiTokenManager` выпускает `<prefix><selector>.<secret>`, plain-токен
  показывается один раз; `ApiTokenGuard` принимает `Authorization: Bearer` и `X-API-Key`, а
  `AuthContext` ограничивает abilities пересечением permissions токена и пользователя/политик.
- **Rate limiting и CSRF.** `RateLimitMiddleware` стоит до auth/handler на login/API/2FA/passkeys,
  поддерживает `FixedWindow`/`SlidingWindow`/`TokenBucket`, `InMemory`/`Redis`/SQL-хранилища и
  `Renesans\RateLimit\ClientIpRateLimitKeyResolver` (доверенные прокси/`ClientIpResolver` из
  `renesans/security`; старый FQCN `Renesans\Security\ClientIpRateLimitKeyResolver` — BC-алиас;
  пакет `security` не зависит от `rate-limit`); в production `RateLimitServiceProvider` запрещает
  неявный `memory`-store (нужен общий store или `allow_implicit_memory: true`); `CsrfMiddleware`
  проверяет `X-CSRF-Token`/`_token` на небезопасных методах, токен ротируется после входа.
- **Security-заголовки и прокси.** `SecurityHeadersMiddleware` добавляет CSP с nonce,
  Permissions-Policy, HSTS (с учётом HTTPS за `TrustedProxies`), COOP/CORP и удаляет
  `Server`/`X-Powered-By`; `ClientIpResolver`/`ForwardedHeader` разбирают `Forwarded` и
  `X-Forwarded-*` только от доверенных адресов.
- **OAuth2/OIDC advanced flows.** Помимо code+PKCE/refresh rotation/client credentials сервер
  поддерживает device grant (RFC 8628), PAR (RFC 9126), DPoP (RFC 9449), JAR/JARM
  (RFC 9101/9205) с Redis/SQL-хранилищами базовых сущностей, Redis/in-memory replay-хранилищами
  и расширенным discovery-документом; интроспекция deny-by-default (`introspectionClients`),
  ротация refresh атомарна через `consumeByHash()`, OIDC JWKS refresh ограничен cooldown 30 с
  против kid-storm; см. [архитектуру OAuth2/OIDC](oauth2-oidc.md).
- **Тесты и conformance.** `packages/security/tests/FuzzConformanceTest.php` детерминированно
  фаззит `CookieParser`, `Uri`, CBOR/COSE WebAuthn, base64url, `ForwardedHeader`, CSP,
  Permissions-Policy и заголовки `ServerRequest`; `oauth2-server` добавляет `FuzzSecurityTest` для
  form/query/PKCE/JWT/JWKS/DPoP/JAR, а интеграционные тесты `auth-storage`/Redis проверяют
  атомарность consume/revokeFamily/CAS.

См. также [гайд по auth](../guides/auth.md) и [2FA/WebAuthn](webauthn-2fa.md).

## Реестр guard'ов, RBAC-БД и audit log

- `AuthManager` строит цепочку через `GuardRegistry`: по умолчанию `jwt → session → api → remember`
  (`RememberMeGuard`), но состав/порядок можно переопределить (`guards:`), выбрать guard по имени
  (`authenticateUsing()`), передать явную цепочку (`authenticateChain()`) или запросить `guard($name)`.
  `PasswordAuthenticator` и `RememberMeManager` остаются отдельными сервисами.
- **RBAC:** пакет `renesans/auth-rbac` (namespace `Renesans\Auth\Rbac`, `Gate` —
  `Renesans\Auth\Rbac\Gate`, BC-алиас `Renesans\Auth\Gate`) содержит
  `InMemoryAccessControlRegistry`, `DatabaseAccessControlRegistry` поверх `RbacSqlExecutorInterface`
  (адаптер `ConnectionAccessControlExecutor` принимает `ConnectionInterface`/`ConnectionPool`),
  `AccessControl`, `PermissionMatcher` и `RbacSchema` (таблицы ролей, прав, `role_permissions`,
  `role_parents`, `user_roles` и ревизия для SQLite/PostgreSQL/MySQL). `AccessControl`
  инвалидируется по ревизии; `Gate`/`AuthContext`/`RequireRoleMiddleware`/
  `RequireAbilityMiddleware` учитывают иерархию, импликации прав и wildcard. Пакет зависит от
  `auth-contracts` и `auth-audit`; `renesans/auth` подключает его транзитивно. В `skeleton`
  таблицы создаются миграцией `create_rbac_tables`.
- **Audit log:** пакет `renesans/auth-audit` (namespace `Renesans\Auth\Audit`):
  `AuditEvent`/`AuditAction`/`AuditOutcome`/`AuditTrail` + реализации `InMemoryAuditLog`,
  `PsrAuditLogger`, `CallableAuditLog`, `NullAuditLog`; `SensitiveDataMasker` рекурсивно скрывает
  пароли/токены/заголовки. События пишут `AuthManager` (login/logout/session),
  `PasswordAuthenticator`/`PasswordResetManager`/`EmailVerificationManager`, `ApiTokenManager`,
  `PasskeyLoginService` из `renesans/auth-passkeys` (+`removePasskey`), `TwoFactorManager`,
  RBAC-мутации. Без настроенного лога — no-op.
- **Passkeys:** `Renesans\Auth\Passkeys\PasskeyLoginService`/`PasskeyAuthenticator`/
  `PasskeyAuthenticationResult`/`PasskeyException` вынесены в `renesans/auth-passkeys` (BC-алиасы
  `Renesans\Auth\Passkey*` сохранены). `renesans/auth` больше не требует `renesans/webauthn`.
- **JWT/ослабление не допускается по умолчанию:** `requireExpiration=true`, минимальная длина
  HMAC-секрета проверяется по алгоритму, `alg` и `typ` пиннятся настройками `JwtOptions`
  (`typ: null` отключает проверку `typ` только явно); API-токены с пустыми permissions — deny-all,
  выпуск токенов разрешён только интерактивной сессии; device verification требует доверенного
  пользователя и fail-closed rate limiter; PKCE `plain` выключен по умолчанию; OIDC требует HTTPS
  для issuer/endpoints (`allowInsecureHttp` только для loopback/dev и `allowedEndpointHosts`
  для несовпадающих хостов).
