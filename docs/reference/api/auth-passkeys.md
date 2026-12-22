# Пакет `renesans/auth-passkeys`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Auth\Passkeys`. Публичных типов: 4.

## `Renesans\Auth\Passkeys\PasskeyAuthenticationResult`

**final readonly class** · namespace `Renesans\Auth\Passkeys`

**Properties**

- `public readonly Renesans\Auth\UserInterface $user`
- `public readonly Renesans\WebAuthn\AuthenticatedCredential $credential`
- `public readonly bool $remember`

**Methods**

- `public function __construct(Renesans\WebAuthn\AuthenticatedCredential $credential, Renesans\Auth\UserInterface $user, bool $remember = false)`
- `public function credential(): Renesans\WebAuthn\AuthenticatedCredential`
- `public function remember(): bool`
- `public function user(): Renesans\Auth\UserInterface`
- `public function userId(): string`

## `Renesans\Auth\Passkeys\PasskeyAuthenticator`

**final class** · namespace `Renesans\Auth\Passkeys`

- Наследует: `Renesans\Auth\Passkeys\PasskeyLoginService`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\Passkeys\PasskeyException`

**final class** · namespace `Renesans\Auth\Passkeys`

- Наследует: `Renesans\Auth\Contracts\AuthException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\Passkeys\PasskeyLoginService`

**class** · namespace `Renesans\Auth\Passkeys`

**Methods**

- `public function __construct(Renesans\WebAuthn\WebAuthnManager $webauthn, Renesans\Auth\UserProviderInterface $provider, Renesans\Auth\AuthManager $authManager, ?Closure $clock = null, ?Renesans\WebAuthn\CredentialStoreInterface $credentialStore = null, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null)`
- `public function beginAuthentication(?string $userId = null, ?array $allowCredentialIds = null): Renesans\WebAuthn\AuthenticationOptions`
- `public function beginRegistration(string $userId, string $userName, string $displayName, ?array $excludeCredentialIds = []): Renesans\WebAuthn\RegistrationOptions`
- `public function beginRegistrationForUser(Renesans\Auth\UserInterface $user, ?array $excludeCredentialIds = []): Renesans\WebAuthn\RegistrationOptions`
- `public function finishAuthentication(Psr\Http\Message\ServerRequestInterface $request, Renesans\WebAuthn\AuthenticationResponse $response, bool $remember = false): Renesans\Auth\Passkeys\PasskeyAuthenticationResult`
- `public function finishAuthenticationFromJson(Psr\Http\Message\ServerRequestInterface $request, array|string $json, bool $remember = false): Renesans\Auth\Passkeys\PasskeyAuthenticationResult`
- `public function finishRegistration(Renesans\WebAuthn\RegistrationResponse $response): Renesans\WebAuthn\RegisteredCredential`
- `public function finishRegistrationFromJson(array|string $json): Renesans\WebAuthn\RegisteredCredential`
- `public function now(): int`
- `public function registerPasskeyForUser(Renesans\Auth\UserInterface $user, ?array $excludeCredentialIds = []): Renesans\WebAuthn\RegistrationOptions`
- `public function removePasskey(string $credentialId, ?string $userId = null): bool`
- `public function webauthn(): Renesans\WebAuthn\WebAuthnManager`

