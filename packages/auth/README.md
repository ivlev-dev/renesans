# renesans/auth

Аутентификация и авторизация для Renesans: пользователи и провайдеры, вход по паролю с rehash, guards для сессии и JWT, remember-me с ротацией токена, Gate/политики и PSR-15 middleware.

## Установка

```bash
composer require renesans/auth
```

Пакет использует `renesans/password`, `renesans/cookie`, `renesans/session`, `renesans/jwt`, `renesans/redis`, `renesans/webauthn` и `renesans/http-message`.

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

- `validate(array $credentials): ?UserInterface` — извлекает непустой строковый `password`, остальные поля передаёт в `retrieveByCredentials()`. Если пользователь не найден или без хеша, вызывает `verifyDummy()` для выравнивания времени. При неверном пароле возвращает `null`. При успехе проверяет `needsRehash()`, сохраняет новый хеш через `updatePassword()` и возвращает обновлённого пользователя (`withPassword()`). Пароли не логируются и исключения на неверные креды не бросаются.

## Guards

`GuardInterface`: `authenticate(ServerRequestInterface $request): ?UserInterface`, `login(ServerRequestInterface $request, UserInterface $user): void`, `logout(ServerRequestInterface $request): void`.

### SessionGuard

`new SessionGuard(UserProviderInterface $provider, string $sessionKey = 'auth.user_id')`.

- `authenticate()` — читает id из `Session`, найденного через `SessionMiddleware::sessionFromRequest()`, и возвращает пользователя из провайдера. Если пользователь не найден, удаляет ключ из сессии.
- `login()` — требует наличие `Session` в запросе (иначе `AuthenticationException`), записывает id и вызывает `$session->regenerate()` для защиты от session fixation; данные, flash и CSRF сохраняются.
- `logout()` — удаляет ключ и вызывает `$session->regenerate()`, сохраняя остальные данные сессии; без сессии — no-op.
- `id(ServerRequestInterface $request): ?string` — идентификатор пользователя из сессии.

### JwtGuard

`new JwtGuard(UserProviderInterface $provider, JwtManager $jwt, string $principalClaim = 'sub', ?\Closure $clock = null)`.

- `authenticate()` — читает `Authorization: Bearer <token>` (схема case-insensitive, допускаются пробелы; при нескольких заголовках используется первый Bearer). Ошибки валидации `JwtException` трактуются как отсутствие аутентификации (`null`). Claim `sub` (или `principalClaim`) приводится из `string|int`; пустой или отсутствующий — `null`. Затем пользователь загружается через `retrieveById()`.
- `issueToken(UserInterface $user, ?int $ttl = 3600, array $extraClaims = []): string` — формирует `sub`, `iat`, `exp` (если `ttl > 0`), `jti` (случайные 16 байт hex, если не задан). `ttl = 0` или `null` — токен без `exp`; отрицательный `ttl` — `InvalidArgumentException`. `extraClaims` не могут перезаписать `sub`, `iat`, `exp`; `jti` из `extraClaims` сохраняется.
- `bearerToken(ServerRequestInterface $request): ?string`, `hasBearer(ServerRequestInterface $request): bool` — разбор заголовка.
- `login()` / `logout()` — бросают `AuthenticationException`: guard stateless.

## Remember-me

- `RememberToken` — `selector`, `userId`, `validatorHash`, `expiresAt` (unix timestamp), `isExpired(int $now)`.
- `RememberTokenStoreInterface`: `find(string $selector)`, `save(RememberToken $token)`, `delete(string $selector)`, `deleteForUser(string $userId)`, `gc(int $now): int`.
- `InMemoryRememberTokenStore` — хранилище в памяти для тестов; `count()`, `all()`, `gc()`.
- `RememberMeOptions` — `cookieName` (`renesans_remember`), `lifetime` (2592000), `secure` (`true`, как в `SessionOptions`), `httpOnly` (`true`), `sameSite` (`Lax`), `path` (`/`), `domain` (`null`), `partitioned` (`false`), `selectorBytes` (16), `validatorBytes` (32). Для локальной разработки по HTTP укажите `secure: false`.

`RememberMeManager(RememberTokenStoreInterface $store, UserProviderInterface $provider, RememberMeOptions $options = new RememberMeOptions(), ?\Closure $clock = null)`:

- `login(ServerRequestInterface $request, UserInterface $user): Cookie` / `issueCookie(UserInterface $user): Cookie` — генерирует случайные selector и validator (base64url), сохраняет `RememberToken` с `hash('sha256', $validator)` и сроком `now + lifetime`, возвращает cookie `selector:validator` с атрибутами из options.
- `authenticate(ServerRequestInterface $request): RememberAuthenticationResult` — читает cookie, проверяет формат, находит токен, срок и `hash_equals()` хеша валидатора, загружает пользователя. При успехе удаляет старый selector, выпускает новый токен и cookie (ротация), возвращает `user`, `cookie`, `forgetCookie = null`, `viaRemember = true`. При истёкшем/неизвестном токене или неизвестном пользователе удаляет токен и возвращает `forgetCookie` (`Max-Age=0`, пустое значение, те же name/path/domain/атрибуты). При неверном валидаторе возвращает `forgetCookie` без удаления токена (защита от DoS по чужому selector). Без cookie — пустой результат.
- `logout(ServerRequestInterface $request): ?Cookie` — удаляет токен по selector и возвращает просроченную cookie (или `null`, если cookie не было).
- `clearForUser(string $userId): void` — удаляет все токены пользователя.
- `forgetCookie(): Cookie`, `getOptions(): RememberMeOptions`, `now(): int`.

## Авторизация

`Gate`:

- `define(string $ability, callable $callback): self` — callback вызывается как `(UserInterface $user, mixed ...$arguments): bool`.
- `policy(string $modelClass, object|callable $policy): self` — объект-политика с методами по именам abilities (`method(UserInterface $user, mixed ...$arguments): bool`) или callable `(UserInterface $user, string $ability, mixed ...$arguments): bool`.
- `allows(?UserInterface $user, string $ability, mixed ...$arguments): bool` — `null` всегда запрещён; permissions пользователя проверяются на точное совпадение или `'*'`; затем ability callback; затем политика для класса первого аргумента, его родителей или интерфейсов. `denies()` — отрицание.
- `authorize(?UserInterface $user, string $ability, mixed ...$arguments): void` — бросает `AuthorizationException` с `getAbility()` и `getUser()`, код 403.

`AuthContext` (readonly): свойства и методы `user`, `guard`, `viaRemember`, `apiTokenPermissions` (опциональный `list<string>|null`), `isAuthenticated()`, `isApiToken()`, `user()`, `id()`, `guard()`, `viaRemember()`, `apiTokenPermissions()`, `hasRole(string $role)`, `hasPermission(string $permission)` (учитывает `'*'` и ограничения API-токена), `can(string $ability, mixed ...$arguments)`, `cannot()`, `authorize()`. Для API-токена `guard = 'api'`; если у токена заданы непустые permissions без `'*'`, ability должна входить в permissions токена (пересечение с правами пользователя/callback политики), иначе действуют обычные правила. Пустые permissions или `'*'` не ограничивают токен.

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
- `ApiTokenOptions`: `prefix` (`rnsp_`), `defaultTtl` (`null`), `selectorBytes` (16), `tokenBytes` (32).
- Формат plain-токена: `<prefix><selector>.<secret>`, где selector и secret — канонический base64url; в хранилище лежат только selector и `hash('sha256', полный plain-токен)`. `fingerprint` — безопасный для отображения префикс.
- `ApiTokenStoreInterface`: `save`, `findBySelector`, `findById` (id = selector), `listForUser`, `revoke($id, $revokedAt)`, `revokeAllForUser($userId, $revokedAt)`, `touchLastUsed`, `gc`. Реализации: `InMemoryApiTokenStore`, `RedisApiTokenStore` (TTL по `expiresAt`, user set-индекс, JSON-значение, GC).

`ApiTokenManager(ApiTokenStoreInterface $store, ApiTokenOptions $options = new ApiTokenOptions(), ?\Closure $clock = null)`:

- `issue(string $userId, string $name, ?array $permissions = null, ?int $expiresAt = null, array $metadata = []): IssuedApiToken` — при `expiresAt = null` применяет `defaultTtl`; прошедший `expiresAt`, пустые id/name, невалидные permissions/metadata дают `ApiTokenException`.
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

`AuthMiddleware`, `RequireAuthMiddleware`, `RequireRoleMiddleware`, `RequireAbilityMiddleware` работают с API-токеном без изменений: контекст получает `guard = 'api'`, `RequireAbilityMiddleware`/`AuthContext::can()` учитывают пересечение permissions токена и прав пользователя/политик.

## Password reset

- `PasswordResetToken` (readonly): `userId`, `tokenHash`, `expiresAt`, `createdAt`, `isExpired(int $now)`.
- `PasswordResetTokenResult`: `plainToken` (только для письма), `token`, `userId()`, `expiresAt()`, `token()`.
- `PasswordResetOptions`: `ttl` (3600), `tokenBytes` (32).
- `PasswordResetStoreInterface`: `save` (инвалидирует прежние токены пользователя), `findByTokenHash`, `consume($tokenHash, $now)` (атомарно одноразово), `deleteByTokenHash`, `deleteForUser`, `gc`. Реализации: `InMemoryPasswordResetStore`, `RedisPasswordResetStore` (ключ по SHA-256 токена с TTL, user set-индекс, атомарный `GET+DEL` через Lua, GC повреждённых/истёкших ключей).

`PasswordResetManager(PasswordResetStoreInterface $store, UserProviderInterface $provider, PasswordHasher $hasher, ?PasswordPolicy $policy = null, PasswordResetOptions $options = new PasswordResetOptions(), ?\Closure $clock = null)`:

- `request(string $userId): PasswordResetTokenResult` — проверяет пользователя, генерирует случайный base64url-токен, сохраняет только `hash('sha256', токен)`, инвалидирует прежние токены, возвращает plain-токен для письма. Неизвестный пользователь — `PasswordResetException`.
- `validateToken(string $plainToken): ?string` — возвращает `userId` без consume; истёкший/неизвестный токен удаляется/даёт `null`.
- `resetPassword(string $plainToken, string $newPassword): ?UserInterface` — проверяет токен и срок, валидирует пароль через `PasswordPolicy` (`PasswordPolicyException` при слабом пароле, токен при этом не тратится), атомарно consume-ит токен, хеширует `PasswordHasher` и вызывает `provider->updatePassword()`, возвращает обновлённого пользователя. Невалидный/истёкший/уже использованный токен или отсутствующий пользователь — `null`; повторное использование невозможно.
- `revokeForUser(string $userId): void`, `gc(int $now): int`, `options()`, `now()`.

## Email verification

Устроено аналогично password reset; email/пользовательские атрибуты остаются в приложении/провайдере, в токене хранится только `userId`.

- `EmailVerificationToken` (`userId`, `tokenHash`, `expiresAt`, `createdAt`), `EmailVerificationResult` (`plainToken`, `token`), `EmailVerificationOptions` (`ttl` 86400, `tokenBytes` 32).
- `EmailVerificationStoreInterface`: `save`, `findByTokenHash`, `consume`, `deleteByTokenHash`, `deleteForUser`, `gc`; реализации `InMemoryEmailVerificationStore` и `RedisEmailVerificationStore` (TTL, user-индекс, атомарный consume, GC).
- `EmailVerificationManager(EmailVerificationStoreInterface $store, UserProviderInterface $provider, EmailVerificationOptions $options = new EmailVerificationOptions(), ?\Closure $clock = null, ?callable $onVerified = null)`: `request(string $userId): EmailVerificationResult` (инвалидирует прежние, `EmailVerificationException` для неизвестного пользователя), `validateToken(string $plainToken): ?string`, `verify(string $plainToken): ?UserInterface` (одноразовый consume, при успехе вызывает `onVerified($user)`, повтор/invalid/expired — `null`), `revokeForUser()`, `gc()`, `options()`, `now()`.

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

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/auth/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/auth
```
