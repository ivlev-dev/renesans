# Пакет `renesans/auth-contracts`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Auth\Contracts`. Публичных типов: 3.

## `Renesans\Auth\Contracts\AuthException`

**class** · namespace `Renesans\Auth\Contracts`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\Contracts\AuthorizationException`

**final class** · namespace `Renesans\Auth\Contracts`

- Наследует: `Renesans\Auth\Contracts\AuthException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(?string $ability = null, ?Renesans\Auth\Contracts\UserInterface $user = null, string $message = '')`
- `public function getAbility(): ?string`
- `public function getUser(): ?Renesans\Auth\Contracts\UserInterface`

## `Renesans\Auth\Contracts\UserInterface`

**interface** · namespace `Renesans\Auth\Contracts`

**Methods**

- `public function getAuthIdentifier(): string`
- `public function getAuthPassword(): ?string`
- `public function getPermissions(): array`
- `public function getRoles(): array`
- `public function withPassword(string $passwordHash): static`

