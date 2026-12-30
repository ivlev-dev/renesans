# Архитектура WebAuthn/passkeys и 2FA

Пакеты: [`renesans/webauthn`](https://github.com/ivlev-dev/renesans/blob/main/packages/webauthn/README.md),
[`renesans/two-factor`](https://github.com/ivlev-dev/renesans/blob/main/packages/two-factor/README.md),
[`renesans/auth`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth/README.md),
[`renesans/auth-contracts`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-contracts/README.md) (`UserInterface`/`AuthException`),
[`renesans/auth-rbac`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-rbac/README.md) (`Gate`/RBAC),
[`renesans/auth-passkeys`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-passkeys/README.md),
[`renesans/auth-audit`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-audit/README.md),
[`renesans/auth-storage-webauthn`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage-webauthn/README.md),
[`renesans/auth-storage-two-factor`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage-two-factor/README.md).

## WebAuthn: регистрация

```mermaid
sequenceDiagram
    participant Browser
    participant App
    participant WA as WebAuthnManager
    participant CS as ChallengeStore
    participant CR as CredentialStore
    participant Auth as Authenticator

    App->>WA: beginRegistration(userId, userName, displayName, excludeIds)
    WA->>CS: store(challenge, ChallengeData registration userId rpId ttl)
    WA-->>App: RegistrationOptions
    App-->>Browser: options JSON
    Browser->>Auth: navigator.credentials.create(publicKey)
    Auth-->>Browser: clientDataJSON + attestationObject
    Browser->>App: POST finish JSON
    App->>WA: finishRegistrationFromJson(payload)
    WA->>CS: consume(challenge)
    CS-->>WA: ChallengeData or null
    WA->>WA: validate clientData type origin crossOrigin
    WA->>WA: decode CBOR attestationObject
    WA->>WA: validate rpIdHash UP UV AT extensions
    WA->>WA: verify attestation none or packed
    WA->>CR: find existing credential and save RegisteredCredential
    WA-->>App: RegisteredCredential
```

## WebAuthn: аутентификация

```mermaid
sequenceDiagram
    participant Browser
    participant App
    participant WA as WebAuthnManager
    participant CS as ChallengeStore
    participant CR as CredentialStore
    participant Auth as Authenticator

    App->>WA: beginAuthentication(userId or null, allowIds)
    WA->>CR: findByUserId if userId given
    WA->>CS: store(challenge, ChallengeData authentication)
    WA-->>App: AuthenticationOptions
    App-->>Browser: options JSON
    Browser->>Auth: navigator.credentials.get(publicKey)
    Auth-->>Browser: signature + authenticatorData + clientDataJSON
    Browser->>App: POST finish JSON
    App->>WA: finishAuthenticationFromJson(payload)
    WA->>CS: consume(challenge)
    WA->>WA: validate type webauthn.get origin rpIdHash UP UV
    WA->>CR: findByCredentialId(credentialId)
    CR-->>WA: Credential or null
    WA->>WA: check allowCredentials userId userHandle
    WA->>WA: CoseKey.verify(signature, authData + SHA256(clientData))
    alt signCount stored > 0 and new <= stored
        WA-->>App: CredentialCloneDetectedException
    else new > stored
        WA->>CR: updateSignCount(credentialId, new)
        WA-->>App: AuthenticatedCredential
    else stored == 0 and new == 0
        WA-->>App: AuthenticatedCredential passkey
    end
    App->>App: login user via AuthManager / PasskeyLoginService
```

Особенности безопасности:

- challenge генерируется `random_bytes(challengeBytes)` (32 байта по умолчанию), расходуется до
  проверки origin/type и хранится по SHA-256 в Redis/SQL-хранилищах;
- `allowedOrigins` нормализуются и сравниваются строго; `crossOrigin: true` отклоняется;
- `rpId` — ASCII/punycode-домен, `rpIdHash = SHA-256(rpId)` сравнивается через `hash_equals()`;
- attestation: `none` и `packed` (self и basic `x5c`); для basic-цепочки можно передать callback
  проверки доверия, иначе проверяется только подпись leaf-сертификатом;
- COSE_Key отклоняет `alg=none`, неизвестные алгоритмы, несовместимые кривые, точки вне кривой,
  RSA < 2048 бит;
- `signCount`: при `stored > 0` и `new <= stored` — `CredentialCloneDetectedException`; нулевые
  счётчики разрешены для passkeys.

## 2FA: enrollment и вход

```mermaid
flowchart TD
    Start["beginEnrollment(userId, account)"] --> Gen["Generate TOTP secret + recovery codes"]
    Gen --> Pending["Store pending secret + pending recovery hashes"]
    Pending --> Show["Show otpauth URI and recovery codes once"]
    Show --> Confirm["confirmEnrollment(userId, totpCode)"]
    Confirm -->|valid TOTP with replay protection| Enable["Move pending to active, enable 2FA"]
    Confirm -->|invalid| Pending
    Enable --> Login["Login flow"]

    Login --> Attempt["TwoFactorLoginService.attempt(request, credentials, remember)"]
    Attempt --> Pass["PasswordAuthenticator.validate(credentials)"]
    Pass -->|invalid| Failed["failed: no session change"]
    Pass -->|valid and 2FA disabled| Authed["AuthManager.login -> authenticated"]
    Pass -->|valid and 2FA enabled| Challenge["TwoFactorChallengeManager.begin in Session"]
    Challenge --> NeedCode["challenge_required: no auth.user_id, no remember cookie"]
    NeedCode --> Verify["POST code with TwoFactorChallengeMiddleware"]
    Verify --> Check{"code valid?"}
    Check -->|no, attempts left| Retry["Increment attempts, return null"]
    Check -->|no, limit reached| Exhausted["Clear challenge, TooManyAttemptsException"]
    Check -->|expired| Expired["Clear challenge, ChallengeExpiredException"]
    Check -->|TOTP or recovery| LoginOK["AuthManager.login, clear challenge"]
```

2FA-хранилища:

- `TwoFactorStoreInterface` — активный секрет, pending-секрет, pending recovery-хеши, флаг enabled;
- `RecoveryCodeStoreInterface` — хеши recovery-кодов (`PasswordHasher`), атомарный `consume`;
- `TimeStepStoreInterface` — резервация шага TOTP для replay-защиты (монотонный `lastUsed`);
  `TwoFactorManager::create()` без явного `TimeStepStoreInterface` бросает
  `InsecureTimeStepStoreException` (in-memory replay-защита — только явный opt-in
  `TwoFactorOptions::allowInMemoryReplayProtection = true` для тестов/одного процесса);
- реализации: `InMemory*`, `Redis*`, `Database*` из `auth-storage-two-factor` (SQLite/PostgreSQL/
  MySQL через `AuthSchema`). Активный и pending TOTP-секреты шифруются at rest через `SecretCipher`
  (callbacks `encrypt($plaintext, $aad)`/`decrypt($ciphertext, $aad)`, AAD = `userId` + поле) в
  `DatabaseTwoFactorStore` и `RedisTwoFactorStore`; без callbacks операции с секретами fail-closed
  (`TwoFactorException`), plaintext/base64 не пишутся. Старые base64-секреты не читаются —
  пере-enrollment/миграция; в `skeleton` callbacks построены на `Encrypter` из `APP_KEY` (≥32
  символов, без ключа 2FA fail-closed).
- WebAuthn challenges/credentials: `InMemory*`, `Redis*`, `Database*` из
  `auth-storage-webauthn` (SQLite/PostgreSQL/MySQL через `AuthSchema`).

## Интеграция с AuthManager

`Renesans\Auth\Passkeys\PasskeyLoginService` (пакет `renesans/auth-passkeys`; BC-алиас
`Renesans\Auth\PasskeyLoginService` сохранён) связывает `WebAuthnManager` с
`UserProviderInterface` (контракт `Renesans\Auth\Contracts\UserInterface` из
`renesans/auth-contracts`, BC-алиас старого `Renesans\Auth\UserInterface`) и `AuthManager`
(`renesans/auth`, авторизация `Gate`/RBAC — в `renesans/auth-rbac`):
проверяет существование пользователя, завершает ceremony и вызывает `AuthManager::login()`
(сессия + remember-cookie через `CookieJar`). `TwoFactorLoginService` не использует
`AuthManager::attempt()` для пользователей с 2FA, чтобы не создать сессию до второго фактора;
после успешного кода он вызывает `AuthManager::login()`.

## Хранилища SQL

```mermaid
erDiagram
    WEBAUTHN_CREDENTIALS {
      string credential_id PK
      string user_id
      string public_key_cose
      string user_name
      int sign_count
      string aaguid
      text transports
      smallint backup_eligible
      smallint backup_state
      bigint created_at
      bigint updated_at
    }
    WEBAUTHN_CHALLENGES {
      string challenge_hash PK
      string user_id
      string type
      text data
      bigint expires_at
    }
    TWO_FACTOR_USERS {
      string user_id PK
      string secret
      string pending_secret
      text pending_recovery_codes
      smallint enabled
      bigint enabled_at
    }
    TWO_FACTOR_RECOVERY_CODES {
      string user_id PK
      text hashed_codes
    }
    TWO_FACTOR_TIME_STEPS {
      string time_key PK
      int step PK
      bigint expires_at
    }
    TWO_FACTOR_TIME_STEP_STATE {
      string time_key PK
      int last_used_step
    }
```

Redis-хранилища используют префиксы ключей и Lua для атомарных операций (`consume` challenge,
CAS recovery-кода, `reserve` шага TOTP, атомарный `enable` 2FA). `AuthSchema` создаёт все таблицы
идемпотентно и поддерживает префикс таблиц до 16 символов.

См. также [гайд по 2FA и WebAuthn](../guides/two-factor-webauthn.md).
