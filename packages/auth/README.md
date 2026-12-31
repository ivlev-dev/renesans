# renesans/auth

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Аутентификация для Renesans: пользователи и провайдеры, вход по паролю с rehash, guards для сессии и JWT, remember-me с ротацией токена, API-токены, сброс пароля, подтверждение email и PSR-15 middleware. Авторизация (Gate, роли, права, RBAC-реестры) вынесена в пакет `renesans/auth-rbac` и подключается транзитивно.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth":"0.1.0"}}}'
composer require renesans/auth:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Пакет использует `renesans/auth-contracts` (общие `UserInterface`, `AuthException`, `AuthorizationException`), `renesans/auth-rbac` (Gate и RBAC), `renesans/auth-audit` (аудит), `renesans/password`, `renesans/cookie`, `renesans/session`, `renesans/jwt` и `renesans/http-message`. Passkey/WebAuthn-интеграция вынесена в `renesans/auth-passkeys` (`suggest`), `renesans/redis` опционален (`suggest`) и нужен только для Redis-хранилищ. Namespace `Renesans\Auth\Rbac\*` сохранён (классы физически в `renesans/auth-rbac`), `Renesans\Auth\Gate` и контракты `Renesans\Auth\UserInterface`/`AuthException`/`AuthorizationException` доступны как BC-алиасы (`Renesans\Auth\Contracts\*` в `renesans/auth-contracts`). Старые FQCN passkey-классов `Renesans\Auth\Passkey*` сохранены BC-алиасами в `renesans/auth-passkeys`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\JwtGuard;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\RequireAbilityMiddleware;
use Renesans\Auth\RequireAuthMiddleware;
use Renesans\Auth\SessionGuard;
use Renesans\Cookie\CookieMiddleware;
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

$rememberStore = new Renesans\Auth\InMemoryRememberTokenStore();
$rememberMe = new RememberMeManager(
    $rememberStore,
    $provider,
    new RememberMeOptions(secure: false),
);

$jwt = new JwtManager(new HmacKey('change-me'));
$jwtGuard = new JwtGuard($provider, $jwt);

$gate = new Gate();
$gate->define(
    'posts.update',
    static fn (Renesans\Auth\UserInterface $user, string $postId = ''): bool => $user->getAuthIdentifier() === 'user-1',
);

$manager = new AuthManager(
    new SessionGuard($provider),
    new PasswordAuthenticator($provider, $hasher),
    $jwtGuard,
    $rememberMe,
    $gate,
);

$authMiddleware = new AuthMiddleware($manager);
$requireAuth = new RequireAuthMiddleware();
$requireAbility = new RequireAbilityMiddleware('posts.update', arguments: ['post-1']);
```

Рекомендуемый порядок PSR-15 middleware:

```text
CookieMiddleware (необязательно, AuthMiddleware создаст CookieJar сам)
  -> SessionMiddleware
  -> AuthMiddleware
  -> RequireAuthMiddleware / RequireAbilityMiddleware / RequireRoleMiddleware
  -> обработчик
```

`SessionMiddleware` должен выполняться до `AuthMiddleware`, чтобы `SessionGuard::login()` и восстановление сессии по remember-me получили объект `Session` из атрибутов запроса. `AuthMiddleware` создаёт `CookieJar` (или переиспользует существующий), кладёт `AuthContext` в атрибут `AuthContext::class` и применяет jar к ответу.

## Пользователи и провайдеры

`UserInterface`:

- `getAuthIdentifier(): string`
- `getAuthPassword(): ?string`
- `getRoles(): array` (`list<string>`)
- `getPermissions(): array` (`list<string>`)
- `withPassword(string $passwordHash): static`

`GenericUser` — immutable value object с `id`, `passwordHash`, `roles`, `permissions` и произвольными `attributes`. Доступны `getAttribute(string $key, mixed $default = null)`, `hasAttribute()`, `getAttributes()`, `getName()`, `getEmail()`, а также `withPassword()`, `withRoles()`, `withPermissions()`, `withAttributes()`.

`UserProviderInterface`:

- `retrieveById(string $id): ?UserInterface`
- `retrieveByCredentials(array $credentials): ?UserInterface`
- `updatePassword(UserInterface $user, string $newPasswordHash): void`

`InMemoryUserProvider` для тестов и примеров: `add(UserInterface $user, array $credentials = [])`, `retrieveById()`, `retrieveByCredentials()` (совпадение по всем переданным не-password полям), `updatePassword()` (сохраняет пользователя через `withPassword()`), `users()`, `count()`.

### Провайдер под ORM/БД

```php
<?php

declare(strict_types=1);

use Renesans\Auth\GenericUser;
use Renesans\Auth\UserInterface;
use Renesans\Auth\UserProviderInterface;

final class OrmUserProvider implements UserProviderInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function retrieveById(string $id): ?UserInterface
    {
        $statement = $this->pdo->prepare('SELECT id, password_hash, roles, permissions FROM users WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function retrieveByCredentials(array $credentials): ?UserInterface
    {
        $fields = [];
        foreach ($credentials as $key => $value) {
            if ($key !== 'password' && is_string($value)) {
                $fields[$key] = $value;
            }
        }

        if ($fields === []) {
            return null;
        }

        $where = implode(' AND ', array_map(static fn (string $key): string => $key . ' = ?', array_keys($fields)));
        $statement = $this->pdo->prepare(
            'SELECT id, password_hash, roles, permissions FROM users WHERE ' . $where,
        );
        $statement->execute(array_values($fields));
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function updatePassword(UserInterface $user, string $newPasswordHash): void
    {
        $statement = $this->pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $statement->execute([$newPasswordHash, $user->getAuthIdentifier()]);
    }

    private function hydrate(array $row): GenericUser
    {
        return new GenericUser(
            (string) $row['id'],
            is_string($row['password_hash']) ? $row['password_hash'] : null,
            json_decode((string) $row['roles'], true, 512, JSON_THROW_ON_ERROR),
            json_decode((string) $row['permissions'], true, 512, JSON_THROW_ON_ERROR),
        );
    }
}
```

## PasswordAuthenticator

`new PasswordAuthenticator(UserProviderInterface $provider, PasswordHasher $hasher)`.

> **Пароли/bcrypt 72 байта:** `PasswordHasher::hash()` для bcrypt бросает `PasswordException` на пароль >72 байт; `PasswordPolicy::forHasher($hasher)`/`fromHasherOptions($options)` подбирает `maxBytes: 72` для bcrypt (см. `packages/password/README.md`).

- `validate(array $credentials): ?UserInterface` — извлекает непустой строковый `password`, остальные поля передаёт в `retrieveByCredentials()`. Если пользователь не найден или без хеша, вызывает `verifyDummy()` для выравнивания времени. При неверном пароле возвращает `null`. При успехе проверяет `needsRehash()`, сохраняет новый хеш через `updatePassword()` и возвращает обновлённого пользователя (`withPassword()`). Пароли не логируются и исключения на неверные креды не бросаются.

## Guards

`GuardInterface`: `authenticate(ServerRequestInterface $request): ?UserInterface`, `login(ServerRequestInterface $request, UserInterface $user): void`, `logout(ServerRequestInterface $request): void`.

### SessionGuard

`new SessionGuard(UserProviderInterface $provider, string $sessionKey = 'auth.user_id')`.

- `authenticate()` — читает id из `Session`, найденного через `SessionMiddleware::sessionFromRequest()`, и возвращает пользователя из провайдера. Если пользователь не найден, удаляет ключ из сессии.
- `login()` — требует наличие `Session` в запросе (иначе `AuthenticationException`), записывает id, вызывает `$session->regenerate()` (защита от session fixation) и `$session->regenerateCsrfToken()`; данные и flash сохраняются, но **CSRF-токен ротируется**, поэтому клиенту нужно передать новый токен (например, через `/auth/csrf` или ответ).
- `logout()` — удаляет ключ, вызывает `$session->regenerate()` и `$session->regenerateCsrfToken()`; без сессии — no-op. После `login()`/`logout()` старый `X-CSRF-Token`/`_token` больше не принимается (`403`).
- `id(ServerRequestInterface $request): ?string` — идентификатор пользователя из сессии.

### JwtGuard

`new JwtGuard(UserProviderInterface $provider, JwtManager $jwt, string $principalClaim = 'sub', ?\Closure $clock = null)`.

- `authenticate()` — читает `Authorization: Bearer <token>` (схема case-insensitive, допускаются пробелы; при нескольких заголовках используется первый Bearer). Ошибки валидации `JwtException` трактуются как отсутствие аутентификации (`null`). Claim `sub` (или `principalClaim`) приводится из `string|int`; пустой или отсутствующий — `null`. Затем пользователь загружается через `retrieveById()`.
- `issueToken(UserInterface $user, ?int $ttl = 3600, array $extraClaims = []): string` — формирует `sub`, `iat`, `exp` (если `ttl > 0`), `jti` (случайные 16 байт hex, если не задан). `ttl = 0` или `null` — токен без `exp`; отрицательный `ttl` — `InvalidArgumentException`. `extraClaims` не могут перезаписать `sub`, `iat`, `exp`; `jti` из `extraClaims` сохраняется.
- `bearerToken(ServerRequestInterface $request): ?string`, `hasBearer(ServerRequestInterface $request): bool` — разбор заголовка.
- `login()` / `logout()` — бросают `AuthenticationException`: guard stateless.

## Remember-me

- `RememberToken` — `selector`, `userId`, `validatorHash`, `expiresAt` (unix timestamp), `isExpired(int $now)`.
- `RememberTokenStoreInterface`: `find(string $selector)`, `consume(string $selector, string $validatorHash, int $now): RememberTokenConsumeResult` (атомарно проверяет срок и валидатор, удаляет токен только при совпадении и фиксирует факт использования для reuse detection), `save(RememberToken $token)`, `delete(string $selector)`, `deleteForUser(string $userId)`, `gc(int $now): int`. `RememberTokenConsumeResult` — `consumed($token)`, `rejected()`, `reused($userId)` с `isConsumed()`/`isReuse()`.
- `InMemoryRememberTokenStore` — хранилище в памяти для тестов; `count()`, `all()`, `gc()`.
- `RememberMeOptions` — `cookieName` (`renesans_remember`), `lifetime` (2592000), `secure` (`true`, как в `SessionOptions`), `httpOnly` (`true`), `sameSite` (`Lax`), `path` (`/`), `domain` (`null`), `partitioned` (`false`), `selectorBytes` (16), `validatorBytes` (32). Для локальной разработки по HTTP укажите `secure: false`.

`RememberMeManager(RememberTokenStoreInterface $store, UserProviderInterface $provider, RememberMeOptions $options = new RememberMeOptions(), ?\Closure $clock = null)`:

- `login(ServerRequestInterface $request, UserInterface $user): Cookie` / `issueCookie(UserInterface $user): Cookie` — генерирует случайные selector и validator (base64url), сохраняет `RememberToken` с `hash('sha256', $validator)` и сроком `now + lifetime`, возвращает cookie `selector:validator` с атрибутами из options.
- `authenticate(ServerRequestInterface $request): RememberAuthenticationResult` — читает cookie, проверяет формат и атомарно `consume`-ит токен через хранилище. При успехе загружает пользователя, выпускает новый токен и cookie (ротация), возвращает `user`, `cookie`, `forgetCookie = null`, `viaRemember = true`. При повторном предъявлении уже использованного selector (`isReuse()`) инвалидирует все токены пользователя (`deleteForUser`) и возвращает `forgetCookie`. При истёкшем/неизвестном токене или неизвестном пользователе возвращает `forgetCookie` (`Max-Age=0`, пустое значение, те же name/path/domain/атрибуты); истёкший токен удаляется. При неверном валидаторе токен не удаляется (защита от DoS по чужому selector). Без cookie — пустой результат.
- `logout(ServerRequestInterface $request): ?Cookie` — удаляет токен по selector и возвращает просроченную cookie (или `null`, если cookie не было).
- `clearForUser(string $userId): void` — удаляет все токены пользователя.
- `forgetCookie(): Cookie`, `getOptions(): RememberMeOptions`, `now(): int`.

## Авторизация

> `Gate`, RBAC-реестры, `RbacSchema` и SQL-executor'ы физически находятся в пакете `renesans/auth-rbac` (namespace `Renesans\Auth\Rbac`, для BC `Renesans\Auth\Gate` — алиас `Renesans\Auth\Rbac\Gate`). Контракты `UserInterface`, `AuthException`, `AuthorizationException` — в `renesans/auth-contracts` (`Renesans\Auth\Contracts\*` с BC-алиасами старых имён). Подробности — в `packages/auth-rbac/README.md`.

`Gate` (`Renesans\Auth\Rbac\Gate`, BC-алиас `Renesans\Auth\Gate`):

- `define(string $ability, callable $callback): self` — callback вызывается как `(UserInterface $user, mixed ...$arguments): bool`.
- `policy(string $modelClass, object|callable $policy): self` — объект-политика с методами по именам abilities (`method(UserInterface $user, mixed ...$arguments): bool`) или callable `(UserInterface $user, string $ability, mixed ...$arguments): bool`.
- `allows(?UserInterface $user, string $ability, mixed ...$arguments): bool` — `null` всегда запрещён; permissions API-токена проверяются первыми (пустой список запрещает всё, `*`/список — allowlist); далее **authoritative** ability callback, затем политика для класса первого аргумента, его родителей или интерфейсов; только если ни callback, ни политика не найдены — fallback на `allowsPermission($user, $ability)` (права пользователя/RBAC). `denies()` — отрицание.
- `authorize(?UserInterface $user, string $ability, mixed ...$arguments): void` — бросает `AuthorizationException` с `getAbility()` и `getUser()`, код 403.

> **BC-изменение порядка проверки:** раньше permission пользователя мог разрешить ability до вызова callback/политики; теперь callback/политика авторитетны, а `allowsPermission()` используется только как fallback при отсутствии callback/политики.

`AuthContext` (readonly): свойства и методы `user`, `guard`, `viaRemember`, `apiTokenPermissions` (опциональный `list<string>|null`), `isAuthenticated()`, `isApiToken()`, `user()`, `id()`, `guard()`, `viaRemember()`, `apiTokenPermissions()`, `hasRole(string $role)`, `hasPermission(string $permission)` (учитывает `'*'` и ограничения API-токена), `can(string $ability, mixed ...$arguments)`, `cannot()`, `authorize()`. Для API-токена `guard = 'api'`; `apiTokenPermissions = null` означает отсутствие ограничений токена (обычная аутентификация), пустой список `[]` запрещает все ability, а `'*'` или непустой список ограничивают ability пересечением с permissions/ability callback/политикой. `hasRole($role)` для API-токена требует permission `role:<role>` (или `'*'`); токен с permissions без `role:*` не проходит проверку роли.

## AuthManager

`new AuthManager(SessionGuard $sessionGuard, PasswordAuthenticator $authenticator, ?JwtGuard $jwtGuard = null, ?RememberMeManager $rememberMe = null, ?Gate $gate = null, ?ApiTokenGuard $apiTokenGuard = null)`.

- `authenticate(ServerRequestInterface $request): AuthContext` — приоритет источников: JWT Bearer → сессия → API-токен (`Authorization: Bearer` или `X-API-Key`) → remember-me cookie → guest. Если передан `JwtGuard` и в запросе есть Bearer: валидный JWT даёт `guard = 'jwt'`; невалидный JWT при наличии `ApiTokenGuard` пробует аутентифицировать этот же Bearer (или `X-API-Key`) как API-токен (`guard = 'api'`, permissions токена), иначе возвращается guest-контекст с `guard = 'jwt'` без fallback на сессию. Без Bearer/JWT проверяется сессия (`guard = 'session'`), затем API-токен (`guard = 'api'`), затем remember-me (`guard = 'session'`, `viaRemember = true`). Если сессии нет и передан remember-me, выполняется `RememberMeManager::authenticate()`: ротационная или удаляющая cookie кладётся в `CookieJar`; при успехе пользователь логинится в сессию (если `Session` есть в запросе).
- `context()`, `user()`, `check()`, `guest()`, `id()` — работают с `AuthContext` из атрибута запроса, иначе вычисляют его через `authenticate()`.
- `attempt(ServerRequestInterface $request, array $credentials, bool $remember = false): ?UserInterface` — валидирует креды, логинит в сессию и при `remember` выпускает remember-cookie. При неуспехе возвращает `null` и ничего не меняет.
- `login(ServerRequestInterface $request, UserInterface $user, bool $remember = false): void`
- `logout(ServerRequestInterface $request): void` — удаляет auth-ключ и регенерирует сессию, удаляет remember-токен и кладёт удаляющую cookie в jar.
- `gate(): Gate`, `can(ServerRequestInterface $request, string $ability, mixed ...$arguments): bool`, `authorize(...): void` (бросает `AuthorizationException`).
- `queueCookie(ServerRequestInterface $request, Cookie $cookie): void` — кладёт cookie в `CookieJar` из атрибутов запроса; без jar ничего не делает.

Cookies, добавленные в `CookieJar`, попадают в ответ только через `AuthMiddleware` (или `CookieMiddleware`).

## Middleware

- `AuthMiddleware(AuthManager $manager)` — гарантирует `CookieJar` в атрибутах, вычисляет `AuthContext` и кладёт в атрибут `AuthContext::class`, вызывает обработчик и применяет jar к ответу (чужие `Set-Cookie` сохраняются). `AuthMiddleware::contextFromRequest(): ?AuthContext`.
- `RequireAuthMiddleware(callable|ResponseInterface|null $onUnauthenticated = null)` — для гостя/отсутствующего контекста возвращает 401 `Unauthenticated` или кастомный ответ/результат callback.
- `RequireAbilityMiddleware(string $ability, callable|ResponseInterface|null $onUnauthenticated = null, callable|ResponseInterface|null $onForbidden = null, array $arguments = [])` — гость получает 401, аутентифицированный без ability — 403, иначе обработчик.
- `RequireRoleMiddleware(string $role, callable|ResponseInterface|null $onUnauthenticated = null, callable|ResponseInterface|null $onForbidden = null)` — гость получает 401, пользователь без роли — 403.

Исключения: `AuthException` (наследник `RuntimeException`), `AuthenticationException` (код 401), `AuthorizationException` (код 403, хранит ability и пользователя).

## JWT

```php
<?php

declare(strict_types=1);

use Renesans\Auth\JwtGuard;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\Key\HmacKey;

$jwt = new JwtManager(new HmacKey('change-me'));
$guard = new JwtGuard($provider, $jwt);
$token = $guard->issueToken($user, 3600, ['role' => 'editor']);
$claims = $jwt->validate($token)->getClaims();
$userByToken = $guard->authenticate(
    $request->withHeader('Authorization', 'Bearer ' . $token),
);
```

## Redis-хранилища

`renesans/redis` (`RedisClient`) используется для постоянных хранилищ с TTL, индексами по пользователю и GC. Все ключи получают настраиваемый prefix; операции выполняются в корутине, как и в остальных Redis-пакетах. Ошибки Redis оборачиваются в `AuthException`/`ApiTokenException`/`PasswordResetException`/`EmailVerificationException`.

```php
$redis = new Renesans\Redis\RedisClient(Renesans\Redis\RedisOptions::fromArray([
    'host' => 'redis',
    'port' => 6379,
]));

$rememberStore = new Renesans\Auth\RedisRememberTokenStore($redis, 'app:remember:');
$apiTokenStore = new Renesans\Auth\RedisApiTokenStore($redis, 'app:api-token:');
$resetStore = new Renesans\Auth\RedisPasswordResetStore($redis, 'app:password-reset:');
$verificationStore = new Renesans\Auth\RedisEmailVerificationStore($redis, 'app:email-verification:');
```

`RedisRememberTokenStore` хранит JSON `{userId, validatorHash, expiresAt}` по ключу selector с TTL до `expiresAt`, ведёт set-индекс по пользователю для `deleteForUser()`, поддерживает `gc()` и удаляет повреждённые/истёкшие записи. `InMemoryRememberTokenStore` остаётся для тестов.

## API-токены (Personal Access Tokens)

- `ApiToken` (readonly): `id` (selector), `name`, `userId`, `permissions` (`list<string>`), `expiresAt`, `lastUsedAt`, `revokedAt`, `createdAt`, `metadata`, `tokenHash`, `fingerprint`; методы `isRevoked()`, `isExpired()`, `isActive()`, `hasPermission()`, `restrictsPermissions()`, `withLastUsedAt()`, `withRevokedAt()`, `withDetails()`.
- `IssuedApiToken`: `token` (`ApiToken`) и `plainToken` (plain-токен возвращается только при выдаче; не логируйте его).
- `ApiTokenOptions`: `prefix` (`rnsp_`), `defaultTtl` (`2592000` — 30 дней по умолчанию; явный `null` отключает TTL), `selectorBytes` (16), `tokenBytes` (32). `ApiToken::restrictsPermissions()` возвращает `true` для пустого списка permissions (empty `[]` = deny-all).
- Формат plain-токена: `<prefix><selector>.<secret>`, где selector и secret — канонический base64url; в хранилище лежат только selector и `hash('sha256', полный plain-токен)`. `fingerprint` — безопасный для отображения префикс.
- `ApiTokenStoreInterface`: `save`, `findBySelector`, `findById` (id = selector), `listForUser`, `revoke($id, $revokedAt)`, `revokeAllForUser($userId, $revokedAt)`, `touchLastUsed`, `gc`. Реализации: `InMemoryApiTokenStore`, `RedisApiTokenStore` (TTL по `expiresAt`, user set-индекс, JSON-значение, GC).

`ApiTokenManager(ApiTokenStoreInterface $store, ApiTokenOptions $options = new ApiTokenOptions(), ?\Closure $clock = null)`:

- `issue(string $userId, string $name, ?array $permissions = null, ?int $expiresAt = null, array $metadata = []): IssuedApiToken` — при `expiresAt = null` применяет `defaultTtl` (по умолчанию 30 дней; `new ApiTokenOptions(defaultTtl: null)` — бессрочные токены); прошедший `expiresAt`, пустые id/name, невалидные permissions/metadata дают `ApiTokenException`. **BC:** ранее `defaultTtl` был `null`, теперь выпуск без `expiresAt` создаёт токен со сроком 30 дней.
- `find(string $plainToken, ?int $now = null): ?ApiToken` / `verify(...)` — разбирает формат, находит по selector, сравнивает SHA-256 через `hash_equals()`, проверяет `revokedAt` и `expiresAt`.
- `touch(string $id, ?int $now = null)`, `revoke(string $id): ?ApiToken`, `revokeAllForUser(string $userId): int`, `listForUser(string $userId): list<ApiToken>`.
- `rotate(ApiToken $token, ?string $name = null, ?array $permissions = null, ?int $expiresAt = null, ?array $metadata = null): IssuedApiToken` — выпускает новый токен с теми же/переданными параметрами и отзывает старый.
- `options()`, `now()`.

`ApiTokenGuard(ApiTokenManager $manager, UserProviderInterface $provider, bool $allowBearer = true, bool $allowApiKey = true, string $apiKeyHeader = 'X-API-Key')` реализует `GuardInterface`:

- `authenticate(ServerRequestInterface $request): ?UserInterface` — читает `Authorization: Bearer` и/или `X-API-Key` (флаги включают/выключают источники), валидирует через `ApiTokenManager`, загружает пользователя через `retrieveById()`, обновляет `lastUsedAt` и возвращает `UserInterface`.
- `authenticateResult(...): ?ApiTokenAuthenticationResult` — возвращает `user` и `token` (включая permissions), `authenticateToken(...)`, `authenticateTokenResult(...)`, `hasToken()`, `tokensFromRequest()`.
- `issueToken(...)` — удобная делегация в `ApiTokenManager::issue()`.
- `login()` / `logout()` — stateless guard, бросают `AuthenticationException`.

```php
$apiTokenManager = new Renesans\Auth\ApiTokenManager(
    $apiTokenStore,
    new Renesans\Auth\ApiTokenOptions(prefix: 'rnsp_', defaultTtl: 3600 * 24 * 30),
);
$apiTokenGuard = new Renesans\Auth\ApiTokenGuard($apiTokenManager, $provider);
$issued = $apiTokenManager->issue('user-1', 'CLI', ['posts.update']);
// plain-токен $issued->plainToken отдаётся пользователю один раз

$manager = new AuthManager(
    new SessionGuard($provider),
    new PasswordAuthenticator($provider, $hasher),
    $jwtGuard,
    $rememberMe,
    $gate,
    $apiTokenGuard,
);
// Authorization: Bearer rnsp_<selector>.<secret> или X-API-Key: rnsp_...
```

`AuthMiddleware`, `RequireAuthMiddleware`, `RequireRoleMiddleware`, `RequireAbilityMiddleware` работают с API-токеном без изменений: контекст получает `guard = 'api'`, `RequireAbilityMiddleware`/`AuthContext::can()` учитывают пересечение permissions токена и прав пользователя/callback/политик/политик RBAC, а `RequireRoleMiddleware`/`AuthContext::hasRole()` требуют у токена `role:<role>` или `*`.

## Password reset

- `PasswordResetToken` (readonly): `userId`, `tokenHash`, `expiresAt`, `createdAt`, `isExpired(int $now)`.
- `PasswordResetTokenResult`: `plainToken` (только для письма), `token`, `userId()`, `expiresAt()`, `token()`.
- `PasswordResetOptions`: `ttl` (3600), `tokenBytes` (32).
- `PasswordResetStoreInterface`: `save` (инвалидирует прежние токены пользователя), `findByTokenHash`, `consume($tokenHash, $now)` (атомарно одноразово), `deleteByTokenHash`, `deleteForUser`, `gc`. Реализации: `InMemoryPasswordResetStore`, `RedisPasswordResetStore` (ключ по SHA-256 токена с TTL, user set-индекс, атомарный `GET+DEL` через Lua, GC повреждённых/истёкших ключей).

`PasswordResetManager(PasswordResetStoreInterface $store, UserProviderInterface $provider, PasswordHasher $hasher, ?PasswordPolicy $policy = null, PasswordResetOptions $options = new PasswordResetOptions(), ?\Closure $clock = null, AuditLogInterface|AuditTrail|null $audit = null, callable|array|null $revokers = null)`:

- Политика по умолчанию — `PasswordPolicy::forHasher($hasher)` (для bcrypt включает `maxBytes: 72`); `PasswordHasher::hash()` для bcrypt бросает `PasswordException` на пароль >72 байт.
- `addRevoker(callable $revoker): void` / `$revokers` — callbacks `(string $userId): void`, вызываются после успешной смены пароля (например, отзыв сессий/remember/API-токенов); по умолчанию revoker-ов нет (прежнее поведение).
- `request(string $userId): PasswordResetTokenResult` — генерирует случайный base64url-токен, сохраняет только `hash('sha256', токен)`, инвалидирует прежние токены, возвращает plain-токен для письма. Оба пути (известный и неизвестный пользователь) выполняют одинаковый набор крипто- и store-операций: генерация/hash токена, `save()`, затем ровно один `deleteByTokenHash()` (для неизвестного удаляется временный токен, для известного — несовпадающий probe-hash, реальный токен остаётся); результат возвращается той же формы, чтобы не раскрывать существование аккаунта по ответу/таймингу; причина `user_not_found` пишется только во внутренний audit log. Пустой `userId`/null-byte — `PasswordResetException`.
- `validateToken(string $plainToken): ?string` — возвращает `userId` без consume; истёкший/неизвестный токен удаляется/даёт `null`.
- `resetPassword(string $plainToken, string $newPassword): ?UserInterface` — проверяет токен и срок, валидирует пароль через `PasswordPolicy` (`PasswordPolicyException` при слабом пароле, токен при этом не тратится), атомарно consume-ит токен, хеширует `PasswordHasher`, вызывает `provider->updatePassword()` и revoker-ы, возвращает обновлённого пользователя. Невалидный/истёкший/уже использованный токен или отсутствующий пользователь — `null`; повторное использование невозможно.
- `revokeForUser(string $userId): void`, `gc(int $now): int`, `options()`, `now()`.

## Email verification

Устроено аналогично password reset; email/пользовательские атрибуты остаются в приложении/провайдере, в токене хранится только `userId`.

- `EmailVerificationToken` (`userId`, `tokenHash`, `expiresAt`, `createdAt`, nullable `email`), `EmailVerificationResult` (`plainToken`, `token`), `EmailVerificationOptions` (`ttl` 86400, `tokenBytes` 32).
- `EmailVerificationStoreInterface`: `save`, `findByTokenHash`, `consume`, `deleteByTokenHash`, `deleteForUser`, `gc`; реализации `InMemoryEmailVerificationStore` и `RedisEmailVerificationStore` (TTL, user-индекс, атомарный consume, GC).
- `EmailVerificationManager(EmailVerificationStoreInterface $store, UserProviderInterface $provider, EmailVerificationOptions $options = new EmailVerificationOptions(), ?\Closure $clock = null, ?callable $onVerified = null, AuditLogInterface|AuditTrail|null $audit = null)`: `request(string $userId, ?string $email = null): EmailVerificationResult` — сохраняет email (аргумент или `GenericUser::getEmail()`) в токене; инвалидирует прежние; оба пути выполняют одинаковую последовательность `save()` + один `deleteByTokenHash()`: для неизвестного временный токен удаляется, для известного реальный остаётся; результат той же формы, `user_not_found` фиксируется во внутреннем audit log. `validateToken(string $plainToken): ?string`; `verify(string $plainToken, ?string $expectedEmail = null): ?UserInterface` — одноразовый consume, при наличии сохранённого email сверяет его case-insensitive с `$expectedEmail`/email пользователя (при несовпадении возвращает `null` и пишет audit `email_mismatch`); legacy-токены с `email = null` (после миграции колонки) не проверяют email; до `AuthSchema::upgrade()` чтение строки без колонки `email` fail-closed. При успехе вызывает `onVerified($user)`, повтор/invalid/expired — `null`. Также `revokeForUser()`, `gc()`, `options()`, `now()`.

```php
$passwordReset = new Renesans\Auth\PasswordResetManager($resetStore, $provider, $hasher);
$reset = $passwordReset->request($user->getAuthIdentifier());
// письмо со ссылкой, содержащей $reset->plainToken
$updated = $passwordReset->resetPassword($plainTokenFromRequest, $newPassword);

$emailVerification = new Renesans\Auth\EmailVerificationManager(
    $verificationStore,
    $provider,
    onVerified: static function (UserInterface $user): void {
        // сохранить признак подтверждения email в приложении
    },
);
$verification = $emailVerification->request($user->getAuthIdentifier());
$verifiedUser = $emailVerification->verify($tokenFromLink);
```

## Passkeys / WebAuthn

> Passkey-интеграция вынесена в пакет `renesans/auth-passkeys` (namespace `Renesans\Auth\Passkeys`, старые FQCN `Renesans\Auth\PasskeyLoginService` и др. сохранены BC-алиасами при установленном пакете). Установите пакет [`renesans/auth-passkeys`](../auth-passkeys/README.md) из path-репозитория (`composer require renesans/auth-passkeys:^0.1.0`).

`PasskeyLoginService` (и наследник `PasskeyAuthenticator`) связывает `renesans/webauthn` (`WebAuthnManager`/`PasskeyManager`, `CredentialStoreInterface`, `ChallengeStoreInterface`) с `AuthManager`:

```php
use Renesans\Auth\PasskeyLoginService;
use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;

$webauthn = new WebAuthnManager(
    new WebAuthnOptions(rpId: 'example.com', rpName: 'Example', allowedOrigins: ['https://example.com']),
    new InMemoryCredentialStore(),
    new InMemoryChallengeStore(),
);
$passkeys = new PasskeyLoginService($webauthn, $provider, $manager);
```

Конструктор: `PasskeyLoginService(WebAuthnManager $webauthn, UserProviderInterface $provider, AuthManager $authManager, ?\Closure $clock = null)`.

- `beginRegistration(string $userId, string $userName, string $displayName, ?array $excludeCredentialIds = []): RegistrationOptions` — проверяет наличие пользователя (`PasskeyException`, если нет), делегирует `WebAuthnManager::beginRegistration()`. Помощники: `beginRegistrationForUser(UserInterface $user, ...)`, `registerPasskeyForUser(...)`.
- `finishRegistration(RegistrationResponse $response): RegisteredCredential` / `finishRegistrationFromJson(string|array $json)` — завершает регистрацию; WebAuthnManager гарантирует привязку credential к userId из challenge, сервис дополнительно проверяет существование пользователя.
- `beginAuthentication(?string $userId = null, ?array $allowCredentialIds = null): AuthenticationOptions` — для известного пользователя проверяет его наличие, поддерживает discoverable passkeys (`userId = null`).
- `finishAuthentication(ServerRequestInterface $request, AuthenticationResponse $response, bool $remember = false): PasskeyAuthenticationResult` / `finishAuthenticationFromJson(...)` — завершает ceremony, получает `userId` credential, загружает пользователя через провайдер (иначе `PasskeyException`), вызывает `$authManager->login($request, $user, $remember)` (сессия и remember-cookie через `AuthManager`/`CookieJar`) и возвращает `PasskeyAuthenticationResult` (`credential`, `user`, `remember`, `userId()`, `credential()`, `user()`). Ошибки WebAuthn (подпись, challenge, origin, clone и т.д.) пробрасываются как типизированные исключения `Renesans\WebAuthn\*`.
- `webauthn()`, `now()`.

## Реестр guard'ов и кастомные guard'ы

`GuardRegistry` — упорядоченная коллекция именованных `GuardInterface`:

- `register(string $name, GuardInterface $guard): self`, `remove(string $name): self`
- `has(string $name): bool`, `get(string $name): ?GuardInterface`, `getOrFail(string $name): GuardInterface`
- `all(): array<string, GuardInterface>`, `names(): list<string>`, `count(): int`
- имя guard'а: непустое, `[A-Za-z0-9][A-Za-z0-9_.:-]*`.

`AuthManager` по умолчанию строит реестр в прежнем порядке: `jwt` (если передан) → `session` → `api` (если передан) → `remember` (`RememberMeGuard`, если передан `RememberMeManager`). Итоговый `AuthContext::guard()` для встроенных guard'ов остаётся прежним (`jwt`, `session`, `api`), remember-me даёт `session` и `viaRemember = true`.

Дополнительные необязательные параметры конструктора `AuthManager` (существующие позиционные вызовы не ломаются):

```php
new AuthManager(
    $sessionGuard,
    $authenticator,
    $jwtGuard,
    $rememberMe,
    $gate,
    $apiTokenGuard,
    guards: new GuardRegistry([
        'mTLS' => $mtlsGuard,
        'jwt' => $jwtGuard,
        'session' => $sessionGuard,
        'api' => $apiTokenGuard,
    ]),
    accessControl: $registry, // RBAC, см. ниже
    audit: $auditLog,         // AuditLogInterface|AuditTrail, см. ниже
);
```

- `authenticate($request, ?string $guard = null)` — без имени проходит всю цепочку реестра; с именем проверяет только выбранный guard.
- `authenticateUsing($request, string $guard): AuthContext` — явный выбор guard'а по имени.
- `authenticateChain($request, list<string> $guardNames): AuthContext` — явная цепочка guard'ов в заданном порядке.
- `guards(): GuardRegistry`, `guard(string $name): GuardInterface`.
- `RememberMeGuard(RememberMeManager $manager, SessionGuard $sessionGuard, string $contextGuard = 'session')` — адаптер remember-me к `GuardInterface`; при успехе ротирует cookie, кладёт её в `CookieJar` и логинит пользователя в сессию, если `Session` есть в запросе.
- `PasswordAuthenticator` и `RememberMeManager` остаются отдельными сервисами; `AuthManager::attempt()/login()/logout()` используют `SessionGuard` из реестра (`session` или первый найденный `SessionGuard`), а `queueCookie()` кладёт cookie в jar.

Кастомный guard должен реализовать `GuardInterface`; `AuthManager` при успехе создаёт контекст с именем guard'а из реестра. При переданном `guards` именно его порядок и состав определяют цепочку (включая remember-me, если зарегистрирован `RememberMeGuard`).

## RBAC (роли, права, иерархия)

> RBAC вынесен в отдельный пакет `renesans/auth-rbac` (требуется `renesans/auth` транзитивно). Namespace `Renesans\Auth\Rbac` сохранён, поэтому существующие импорты продолжают работать. Полное описание API и установки — в `packages/auth-rbac/README.md`.

Пространство имён `Renesans\Auth\Rbac`:

- `AccessControlRegistryInterface` — контракт источника данных RBAC: `roles()`, `hasRole()`, `parentsOf($role)`, `permissionsOf($role)`, `implicationsOf($permission)`, `permissions()`. Под него можно написать адаптер под БД/ORM без зависимости от `renesans/database`.
- `MutableAccessControlRegistryInterface` — мутации: `addRole()`, `removeRole()`, `setRoleParents()`, `setRolePermissions()`, `grantRolePermission()`, `revokeRolePermission()`, `setPermissionImplications()`, `invalidateCache()`.
- `RevisionAwareAccessControlRegistryInterface` — `revision(): int` для автоматической инвалидации кэша.
- `InMemoryAccessControlRegistry` — in-memory реализация с конфигом, иерархией ролей и прав, wildcard, кэшем и аудитом мутаций.
- `AccessControl` — вычислитель результативных ролей/прав с кэшем; `invalidateCache()`, `effectiveRoles()`, `effectivePermissions()`, `allowsRole()`, `allowsPermission()`, `allowsRoleForUser()`, `allowsPermissionForUser()`.
- `PermissionMatcher` — `matches()` (поддерживает `*` и частичные wildcard'ы вроде `posts.*`, `reports.*.daily`), `matchesLegacy()` (только точное совпадение или `*`).

Конфиг `InMemoryAccessControlRegistry` (`__construct(array $config = [], AuditLogInterface|AuditTrail|null $audit = null, ?\Closure $clock = null)`, `fromConfig(...)`):

```php
$registry = new Renesans\Auth\Rbac\InMemoryAccessControlRegistry([
    'roles' => [
        'user' => ['permissions' => ['posts.read']],
        'editor' => ['parents' => ['user'], 'permissions' => ['posts.update', 'reports.*']],
        'admin' => ['inherits' => ['editor'], 'permissions' => ['users.manage']],
    ],
    'permissions' => [
        'posts.manage' => ['posts.update', 'posts.select'],
        'super.manage' => ['posts.manage'],
    ],
]);
```

- `parents`/`inherits` — родительские роли (роль наследует их права; обратного наследования нет — эскалация вверх запрещена). Циклы, самоссылки, неизвестные роли/родители, пустые имена и дубликаты ключей конфига отклоняются `InvalidArgumentException`.
- `permissions` — граф импликаций прав: наличие `posts.manage` добавляет `posts.update` и т.д. Транзитивно; циклы отклоняются. Ключи конфига ограничены `roles` и `permissions`.
- Кэш: `AccessControl` кэширует результативные роли/права по набору ролей и прямых прав; при мутациях `InMemoryAccessControlRegistry` увеличивает `revision()`, поэтому кэш инвалидируется автоматически. Для внешних реестров без `RevisionAware...` вызывайте `$accessControl->invalidateCache()` (или `$registry->invalidateCache()`).
- Мутации in-memory реестра пишут audit-события `rbac.*` (`role.added`, `role.parents_updated`, `role.permission_granted`, ...).

Интеграция с `Gate`/`AuthContext`/middleware:

```php
$gate = new Gate($registry);          // или new Gate(); $gate->useAccessControl($registry);
$manager = new AuthManager(..., accessControl: $registry);
$manager->gate()->accessControl();    // ?AccessControl
```

- `Gate::allowsRole(?UserInterface $user, string $role)` — учитывает иерархию ролей; `Gate::allowsPermission(?UserInterface $user, string $permission)` — права из ролей/наследования/импликаций/wildcard. Ability callback/политика авторитетны в `Gate::allows()/allowsWithPermissions()`; `allowsPermission()` используется только как fallback, когда callback/политика не заданы (permissions больше не короткозамыкают callback/политику).
- `AuthContext::hasRole()`/`hasPermission()` делегируют в `Gate`; `hasRole()` для API-токена дополнительно требует permission `role:<role>` или `'*'`; `can()/authorize()` учитывают пересечение с `apiTokenPermissions` (пустой список по-прежнему запрещает всё).
- `RequireRoleMiddleware`/`RequireAbilityMiddleware` работают через `AuthContext` и автоматически начинают учитывать реестр.
- Обратная совместимость: если реестр не задан (`new Gate()`, `AuthManager` без `accessControl`), поведение прежнее — роли проверяются точным совпадением, права — точным совпадением или `*` (без частичных wildcard'ов).

## Аудит действий (Audit Log)

Пространство имён `Renesans\Auth\Audit`:

- `AuditEvent` (immutable `readonly`): `timestamp`, `actorId`, `actorType`, `action`, `resource`, `ip`, `requestId`, `outcome`, `metadata`. Валидирует поля; `metadata` рекурсивно маскируется `SensitiveDataMasker` (ключи с `password/passwd/secret/token/authorization/cookie/api_key/credential/session_id/otp/...`, `code`, значения вида `Bearer ...`/JWT заменяются на `[REDACTED]`; идентификаторы `token_id`, `new_token_id`, `credential_id`, `user_id` сохраняются). `toArray()`, `withMetadata()`.
- `AuditAction` — константы действий (`auth.login.success/failed`, `auth.logout`, `session.invalidated`, `password.changed`, `password.reset.*`, `api_token.issued/revoked/revoked_all/rotated`, `two_factor.enabled/disabled/verify_failed`, `webauthn.registered/registration_failed/authenticated/auth_failed/removed/remove_failed`, `rbac.*`), `AuditOutcome` — `success/failure/denied`.
- `AuditLogInterface::record(AuditEvent): void`; `AuditLogReaderInterface` добавляет `find(AuditQuery): list<AuditEvent>` и `stream(AuditQuery): iterable`.
- `AuditQuery` — фильтры `action`, `actorId`, `outcome`, `resource`, `since`, `until`, `limit`, `offset`.
- Реализации: `InMemoryAuditLog` (с `find/stream/all/count/clear`), `PsrAuditLogger(LoggerInterface $logger, string $level = 'info', string $failureLevel = 'warning')` (пишет `auth.audit {action} {outcome}` с контекстом `action`, `outcome`, `audit`; требует `psr/log`), `CallableAuditLog(callable(AuditEvent): void)` для своего sink/БД, `NullAuditLog` (no-op по умолчанию).
- `AuditTrail(AuditLogInterface $log = new NullAuditLog(), ?\Closure $clock = null)` — удобная фабрика событий: `record(action, outcome, actorId, actorType, request, resource, metadata)`; извлекает `REMOTE_ADDR` и `X-Request-Id` (или атрибут `requestId`) из запроса; `resolve(AuditLogInterface|AuditTrail|null $audit)`.

Интеграция (всё опционально; без логгера — no-op, сигнатуры конструкторов обратно совместимы):

- `AuthManager(..., audit: $log)` — `auth.login.success` (методы `password`, `session`, `passkey`, `remember`), `auth.login.failed`, `auth.logout`, `session.invalidated`; пароли и токены не попадают в metadata.
- `PasswordAuthenticator(..., $audit)` — `password.changed` при rehash; `PasswordResetManager(..., $audit)` — `password.reset.requested/completed/failed` (причины `invalid_token`, `expired_token`, `policy_violation` и т.д., без plain-токена).
- `ApiTokenManager(..., $audit)` — `api_token.issued/revoked/revoked_all/rotated`; логируются `token_id`, `fingerprint`, `permissions`, но не plain-токен и не `tokenHash`.
- `PasskeyLoginService(..., ?CredentialStoreInterface $credentialStore = null, $audit = null)` — `webauthn.registered/registration_failed/authenticated/auth_failed`, а также `removePasskey(string $credentialId, ?string $userId = null): bool` с событиями `webauthn.removed/remove_failed` (проверяет владельца credential, если передан `$userId`).
- `InMemoryAccessControlRegistry(..., $audit)` — `rbac.*` при мутациях.
- `Renesans\TwoFactor\TwoFactorManager` / `::create(..., $audit)` — `two_factor.enabled/disabled/verify_failed` без TOTP/recovery-кодов.

Пример:

```php
$audit = new Renesans\Auth\Audit\InMemoryAuditLog(); // или PsrAuditLogger / CallableAuditLog
$manager = new AuthManager($sessionGuard, $authenticator, audit: $audit);
$reset = new Renesans\Auth\PasswordResetManager($store, $provider, $hasher, audit: $audit);
$tokens = new Renesans\Auth\ApiTokenManager($tokenStore, audit: $audit);
$events = $audit->find(new Renesans\Auth\Audit\AuditQuery(action: 'auth.login.failed'));
```

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/auth/tests packages/auth-rbac/tests packages/auth-contracts/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/auth packages/auth-rbac packages/auth-contracts
```

## RBAC в базе данных

> Классы ниже поставляются пакетом `renesans/auth-rbac` (namespace `Renesans\Auth\Rbac`).

- `Renesans\Auth\Rbac\DatabaseAccessControlRegistry` реализует
  `MutableAccessControlRegistryInterface` и `RevisionAwareAccessControlRegistryInterface` поверх
  `RbacSqlExecutorInterface`; готовый адаптер `ConnectionAccessControlExecutor` принимает
  `ConnectionInterface`/`ConnectionPool`.
- Схема (`RbacSchema`, префикс таблиц, SQLite/PostgreSQL/MySQL) включает роли, права,
  `role_permissions`, `role_parents`, `user_roles` и ревизию. `ensureSchema()` создаёт таблицы,
  `schemaSql(?string $driver = null)` возвращает DDL.
- API: `createRole/addRole/updateRole/deleteRole`, `createPermission/deletePermission`,
  `setRolePermissions/grantRolePermission/revokeRolePermission/setPermissionImplications`,
  `setRoleParents/addRoleParent/removeRoleParent`, `assignRole/revokeRole/rolesForUser/
  usersForRole/userHasRole`, `roles()/permissions()/parentsOf()/childrenOf()/permissionsOf()/
  implicationsOf()`, `revision()`, `invalidateCache()`. Мутации транзакционны, проверяют циклы и
  неизвестные роли/права, пишут аудит `rbac.*`.
- В `skeleton` таблицы RBAC создаёт миграция `create_rbac_tables` с префиксом `app_`.

```php
use Renesans\Auth\Rbac\ConnectionAccessControlExecutor;
use Renesans\Auth\Rbac\DatabaseAccessControlRegistry;

$registry = new DatabaseAccessControlRegistry(
    new ConnectionAccessControlExecutor($connection),
    'app_',
    audit: $auditLog,
);
$registry->ensureSchema();
$registry->createRole('editor', 'Editor', ['user'], ['posts.update', 'reports.*']);
$registry->assignRole((string) $user->getId(), 'editor');
```
