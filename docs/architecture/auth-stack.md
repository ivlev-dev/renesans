# Архитектура auth-стека

Пакеты: [`renesans/auth`](../../packages/auth/README.md),
[`renesans/auth-storage`](../../packages/auth-storage/README.md),
[`renesans/password`](../../packages/password/README.md),
[`renesans/jwt`](../../packages/jwt/README.md),
[`renesans/cookie`](../../packages/cookie/README.md),
[`renesans/session`](../../packages/session/README.md),
[`renesans/csrf`](../../packages/csrf/README.md),
[`renesans/rate-limit`](../../packages/rate-limit/README.md),
[`renesans/two-factor`](../../packages/two-factor/README.md),
[`renesans/webauthn`](../../packages/webauthn/README.md),
[`renesans/oauth2-server`](../../packages/oauth2-server/README.md),
[`renesans/oauth2-client`](../../packages/oauth2-client/README.md),
[`renesans/oidc`](../../packages/oidc/README.md),
[`renesans/security`](../../packages/security/README.md).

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
    PasswordAuthenticator --> UserProviderInterface
    SessionGuard --> UserProviderInterface
    JwtGuard --> UserProviderInterface
    ApiTokenGuard --> UserProviderInterface
```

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
  `sha256(validator)`, сравнение через `hash_equals()`.
- **PasswordResetManager / EmailVerificationManager** выпускают одноразовые токены (в хранилище
  SHA-256), инвалидируют прежние токены пользователя, `consume` атомарен.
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

Production-хранилища `renesans/auth-storage` реализуют те же интерфейсы, что и in-memory/Redis
варианты: `DatabaseRememberTokenStore`, `DatabaseApiTokenStore`, `DatabasePasswordResetStore`,
`DatabaseEmailVerificationStore`, `DatabaseCredentialStore`, `DatabaseChallengeStore`,
`DatabaseTwoFactorStore`, `DatabaseRecoveryCodeStore`, `DatabaseTimeStepStore`,
`DatabaseRateLimitStore`, а также SQL-хранилища OAuth2/OIDC (clients, codes, access/refresh,
client/OIDC states, discovery/JWKS). Device/PAR/DPoP replay-хранилища реализованы в Redis и
in-memory вариантах. Схема создаётся идемпотентно через
`AuthSchema::create($connection)` (с опциональным префиксом таблиц) и может использоваться в
миграции `renesans/migrations`.

## Production-расширения auth-стека

- **Второй фактор и passkeys.** `TwoFactorLoginService::attempt()` не логинит пользователя при
  включённой 2FA, а создаёт session-challenge (TTL и лимит попыток); `verifyCode()` завершает вход
  с remember-me и ротацией сессии. `PasskeyLoginService` объединяет `WebAuthnManager` с
  `AuthManager`, поддерживает discoverable-вход, `remember` и clone detection по `signCount`.
  Challenge/секреты/recovery-коды/time steps хранятся в Redis или SQL, recovery-коды — только
  хеши через `renesans/password`.
- **Password reset и подтверждение email.** `PasswordResetManager` и `EmailVerificationManager`
  выпускают одноразовые токены (в хранилище SHA-256), инвалидируют прежние токены пользователя;
  `consume`/`verify` атомарны в Redis (Lua) и SQL (CAS/транзакции), TTL настраивается опциями.
- **API-токены.** `ApiTokenManager` выпускает `<prefix><selector>.<secret>`, plain-токен
  показывается один раз; `ApiTokenGuard` принимает `Authorization: Bearer` и `X-API-Key`, а
  `AuthContext` ограничивает abilities пересечением permissions токена и пользователя/политик.
- **Rate limiting и CSRF.** `RateLimitMiddleware` стоит до auth/handler на login/API/2FA/passkeys,
  поддерживает `FixedWindow`/`SlidingWindow`/`TokenBucket`, `InMemory`/`Redis`/SQL-хранилища и
  `ClientIpRateLimitKeyResolver` (доверенные прокси из `renesans/security`); `CsrfMiddleware`
  проверяет `X-CSRF-Token`/`_token` на небезопасных методах, токен ротируется после входа.
- **Security-заголовки и прокси.** `SecurityHeadersMiddleware` добавляет CSP с nonce,
  Permissions-Policy, HSTS (с учётом HTTPS за `TrustedProxies`), COOP/CORP и удаляет
  `Server`/`X-Powered-By`; `ClientIpResolver`/`ForwardedHeader` разбирают `Forwarded` и
  `X-Forwarded-*` только от доверенных адресов.
- **OAuth2/OIDC advanced flows.** Помимо code+PKCE/refresh rotation/client credentials сервер
  поддерживает device grant (RFC 8628), PAR (RFC 9126), DPoP (RFC 9449), JAR/JARM
  (RFC 9101/9205) с Redis/SQL-хранилищами базовых сущностей, Redis/in-memory replay-хранилищами
  и расширенным discovery-документом; см.
  [архитектуру OAuth2/OIDC](oauth2-oidc.md).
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
- **RBAC:** кроме `InMemoryAccessControlRegistry` добавлен `DatabaseAccessControlRegistry` поверх
  `RbacSqlExecutorInterface` (адаптер `ConnectionAccessControlExecutor` принимает
  `ConnectionInterface`/`ConnectionPool`). `RbacSchema` создаёт таблицы ролей, прав,
  `role_permissions`, `role_parents`, `user_roles` и таблицу ревизии для SQLite/PostgreSQL/MySQL;
  `AccessControl` инвалидируется по ревизии; `Gate`/`AuthContext`/`RequireRoleMiddleware`/
  `RequireAbilityMiddleware` учитывают иерархию, импликации прав и wildcard. В `skeleton` таблицы
  создаются миграцией `create_rbac_tables`.
- **Audit log:** `AuditEvent`/`AuditAction`/`AuditOutcome`/`AuditTrail` + реализации
  `InMemoryAuditLog`, `PsrAuditLogger`, `CallableAuditLog`, `NullAuditLog`; `SensitiveDataMasker`
  рекурсивно скрывает пароли/токены/заголовки. События пишут `AuthManager` (login/logout/session),
  `PasswordAuthenticator`/`PasswordResetManager`, `ApiTokenManager`, `PasskeyLoginService`
  (+`removePasskey`), `TwoFactorManager`, RBAC-мутации. Без настроенного лога — no-op.
- **JWT/ослабление не допускается по умолчанию:** `requireExpiration=true`, минимальная длина
  HMAC-секрета проверяется по алгоритму; API-токены с пустыми permissions — deny-all, выпуск
  токенов разрешён только интерактивной сессии; device verification требует доверенного
  пользователя и fail-closed rate limiter; PKCE `plain` выключен по умолчанию.
