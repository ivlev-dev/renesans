# renesans/oauth2-server

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

OAuth 2.0 authorization server (RFC 6749): authorization code с обязательным PKCE для public-клиентов, refresh token с ротацией и детектом повторного использования, client credentials, revocation (RFC 7009), introspection (RFC 7662), Bearer middleware (RFC 6750), discovery (RFC 8414) и опциональные JWT access-токены через `renesans/jwt`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/oauth2-server":"0.1.0"}}}'
composer require renesans/oauth2-server:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6, `psr/http-message` ^2.0, `psr/http-server-handler`, `psr/http-server-middleware`, `renesans/http-message`, `renesans/jwt`; `renesans/redis` опционален (`suggest`) и нужен только для Redis-хранилищ.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\OAuth2\Server\Authorization\AuthorizationDecisionInterface;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Endpoint\IntrospectionEndpoint;
use Renesans\OAuth2\Server\Endpoint\RevocationEndpoint;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Middleware\BearerTokenMiddleware;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Support\ServerMetadata;

$clock = static fn (): int => time();
$options = new ServerOptions(
    issuer: 'https://auth.example.com',
    accessTokenTtl: 3600,
    refreshTokenTtl: 2592000,
    authorizationCodeTtl: 600,
    enableRefreshRotation: true,
    clock: $clock,
);

$clients = new InMemoryClientStore();
$clients->addClient(Client::confidential(
    clientId: 'web-app',
    secret: 'app-secret',
    redirectUris: ['https://client.example/callback'],
    scopes: ['openid', 'profile', 'email'],
    allowedGrantTypes: ['authorization_code', 'refresh_token'],
    name: 'Web App',
));
$clients->addClient(Client::public(
    clientId: 'spa',
    redirectUris: ['https://spa.example/callback'],
    scopes: ['read', 'write'],
    allowedGrantTypes: ['authorization_code', 'refresh_token'],
    name: 'SPA',
));
$clients->addClient(Client::confidential(
    clientId: 'service',
    secret: 'service-secret',
    scopes: ['read', 'write'],
    allowedGrantTypes: ['client_credentials'],
    name: 'Service',
));

$codes = new InMemoryAuthorizationCodeStore($clock);
$accessTokens = new InMemoryAccessTokenStore($clock);
$refreshTokens = new InMemoryRefreshTokenStore($clock);

$server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $options);

$tokenEndpoint = $server->tokenEndpoint();
$revocationEndpoint = $server->revocationEndpoint();
$introspectionEndpoint = $server->introspectionEndpoint();
$middleware = $server->bearerMiddleware(['read']);
$metadata = $server->metadata(
    'https://auth.example.com',
    'https://auth.example.com/authorize',
    'https://auth.example.com/token',
    'https://auth.example.com/revoke',
    'https://auth.example.com/introspect',
    'https://auth.example.com/.well-known/jwks.json',
    ['openid', 'profile', 'email', 'read', 'write'],
);
```

### Согласие пользователя (AuthorizationEndpoint)

`AuthorizationEndpoint` валидирует запрос (`GET` query), не редиректит на незарегистрированный `redirect_uri` (возвращает JSON 400), а после валидации делегирует handler-у или decision-callback, который возвращает `AuthorizationResponse` (готовый redirect с `code`/`error` и `state`).

Вариант 1 — decision callback (удобно для формы согласия):

```php
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;

$authEndpoint = AuthorizationEndpoint::withDecision(
    $clients,
    $codes,
    $options,
    static function (AuthorizationRequest $request): AuthorizationRequestResult {
        if (!isLoggedIn()) {
            return AuthorizationRequestResult::deny('login_required', 'User is not authenticated');
        }

        $consent = getStoredConsent($request->client->clientId, $request->scopes);

        if (!$consent->approved) {
            return AuthorizationRequestResult::deny('access_denied', 'User denied the request');
        }

        return AuthorizationRequestResult::approve(
            userId: $consent->userId,
            scopes: $consent->scopes,
            authTime: $consent->authTime,
        );
    },
);
```

Вариант 2 — handler, который сам вызывает `AuthorizationService` для approve/deny:

```php
use Renesans\OAuth2\Server\Authorization\AuthorizationResponse;
use Renesans\OAuth2\Server\Authorization\AuthorizationService;

$authService = $server->authorizationService();

$authEndpoint = new AuthorizationEndpoint(
    $clients,
    $options,
    static function (AuthorizationRequest $request) use ($authService): AuthorizationResponse {
        $decision = resolveConsentFor($request);

        return $decision->approved
            ? $authService->approve($request, $decision->userId, $decision->scopes, $decision->authTime)
            : $authService->deny($request, 'access_denied', 'User denied the request');
    },
);
```

Handler можно передать и через фасад: `$server->authorizationEndpoint($callable)` / `$server->authorizationEndpointWithDecision($decision)`.

## Endpoints

Все endpoint-ы реализуют `Psr\Http\Server\RequestHandlerInterface` и работают с PSR-7/PSR-15 сообщениями из `renesans/http-message`.

### TokenEndpoint (`POST /token`)

- `Content-Type: application/x-www-form-urlencoded`, метод строго `POST`.
- Аутентификация клиента: `Authorization: Basic` (client_id/secret декодируются по RFC 6749 §2.3.1 через url-decode) или form-поля `client_id`/`client_secret`. Способ должен совпадать с зарегистрированным `tokenEndpointAuthMethod` клиента (`client_secret_basic`/`client_secret_post`/`none`), иначе 401 `invalid_client`. Одновременное использование двух способов — `invalid_request`.
- Ответ: JSON `access_token`, `token_type: "Bearer"`, `expires_in`, `refresh_token` (для code/refresh), `scope`; заголовки `Cache-Control: no-store`, `Pragma: no-cache`.
- Ошибки: JSON `error`, `error_description`; `invalid_client` — статус 401 и `WWW-Authenticate: Basic realm="oauth2"`; остальные OAuth-ошибки — 400.

### AuthorizationEndpoint (`GET /authorize`)

Параметры: `response_type=code`, `client_id`, `redirect_uri`, `scope`, `state`, `code_challenge`, `code_challenge_method` (`S256`/`plain`), `nonce`, `prompt`. Если передан `code_challenge`, параметр `code_challenge_method` обязателен и должен быть указан явно (автоподстановка `plain` не выполняется).

- Ошибки с `client_id`/`redirect_uri` (неизвестный клиент, незарегистрированный или неточный redirect URI) — JSON 400 без редиректа.
- Ошибки после валидации redirect URI (`unsupported_response_type`, `invalid_request`, `invalid_scope`, `access_denied`) — redirect 302 на зарегистрированный URI с `error`, `error_description`, `state`.
- Успех — redirect 302 с `code` и `state`; в хранилище сохраняется только sha256-хеш кода.
- Для public-клиентов PKCE обязателен; `code_challenge_method` требуется явно. По умолчанию разрешён только `S256`, метод `plain` отклоняется с `invalid_request`, пока не включена опция `allowPlainPkce: true`.

### RevocationEndpoint (`POST /revoke`, RFC 7009)

- Требует аутентификацию клиента; параметры `token`, `token_type_hint` (`access_token`/`refresh_token`, неизвестный hint игнорируется).
- Всегда 200 с пустым телом для валидного запроса, даже если токен не существует или принадлежит другому клиенту (не раскрывает существование токена).
- Отзыв refresh-токена также отзывает access-токены того же семейства (`familyId`); отзыв access-токена отзывает только его.

### IntrospectionEndpoint (`POST /introspect`, RFC 7662)

- Требует аутентификацию клиента; интроспекция разрешена только client_id из явного allowlist `introspectionClients` (если опция не задана или пуста — 403 `unauthorized_client`). По умолчанию интроспектирующий клиент видит только собственные токены; интроспекция токенов других клиентов возвращает `{"active":false}` и включается явной опцией `introspectionAllowCrossClient: true`.
- Параметры `token`, `token_type_hint`.
- Активный access-токен: `active: true`, `scope`, `client_id`, `sub`, `username` (если есть пользователь), `token_type: "Bearer"`, `exp`, `iat`, `nbf`, `iss`/`aud` (если задан issuer), `jti` (для JWT/при наличии).
- Активный refresh-токен: `active: true`, `scope`, `client_id`, `sub`, `username`, `exp`, `iat`, `nbf`, `iss`/`aud`.
- Неизвестный/истёкший/отозванный токен — `{"active":false}`, статус 200. Заголовки `Cache-Control: no-store`, `Pragma: no-cache`.

## Grants и PKCE

- `authorization_code`: обязательный `redirect_uri` (exact string match), привязка кода к клиенту, одноразовость через `consume()`, проверка срока по `authorizationCodeTtl`, проверка PKCE (`S256`/`plain`, verifier 43–128 символов `[A-Za-z0-9\-._~]`, constant-time сравнение; `code_challenge_method` обязателен при наличии `code_challenge`, `plain` по умолчанию запрещён и разрешается только явной опцией `allowPlainPkce: true`). Для public-клиентов PKCE обязателен и на authorization, и на token endpoint. Семейство выданных токенов привязано к `codeHash`: повторное использование кода (включая гонку `consume()`) отзывает refresh/access-токены всего семейства и его tombstone. Неудачная проверка verifier не сжигает код.
- `refresh_token`: ротация по умолчанию (`enableRefreshRotation: true`) — старый токен атомарно потребляется (`consumeByHash`) и отзывается, новый получает `parentTokenHash`, тот же `familyId` и исходный `authTime`. При отзыве refresh-токена через RevocationEndpoint отзывается всё семейство (refresh и access). Повторное или конкурентное использование отозванного токена отклоняется и отзывает всё семейство (refresh и access). `revokeFamily()` сохраняет tombstone семейства: потомки отозванного семейства не могут быть сохранены (`save()` бросает `Store\FamilyRevokedException`) и отклоняются с `invalid_grant`; если отзыв произошёл до сохранения потомков, победитель гонки получает ошибку и отзывает уже созданные токены. Scope можно сужать, расширять относительно исходного grant или scope клиента нельзя (`invalid_scope`). При `enableRefreshRotation: false` старый refresh остаётся валидным.
- `client_credentials`: только confidential-клиенты; scopes ограничены scopes клиента; при отсутствии параметра `scope` выдаётся пересечение `defaultScopes` с scopes клиента (по умолчанию пустой набор, least privilege). Refresh-токен не выдаётся.
- Неподдерживаемый grant — `unsupported_grant_type`; grant не разрешён клиенту — `unauthorized_client`.

## Storage и Client

Модели (`Renesans\OAuth2\Server\Model`):

- `Client` — `clientId`, `name`, `secretHash`, `redirectUris`, `allowedGrantTypes`, `scopes`, `confidential`, `tokenEndpointAuthMethod`. Фабрики `Client::confidential(...)` (хеширует raw secret через Argon2id с солью; поддерживаются legacy sha256-хеши при `checkSecret()`, а также HMAC-SHA256 с серверным `secretPepper`) и `Client::public(...)`; методы `isPublic()`, `isConfidential()`, `checkSecret()` (constant-time `hash_equals`), `supportsGrant()`, `isAllowedRedirectUri()` (exact match), `scopeSet()`. Значение `tokenEndpointAuthMethod` валидируется в конструкторе. Raw secret не хранится.
- `Scope` и `ScopeSet` — валидация scope-token (пробел/запятая/управляющие символы запрещены), нормализация и дедупликация, `fromString()`, `fromArray()`, `contains()`, `isSubsetOf()`, `diff()`, `intersect()`, `toString()`.
- `AuthorizationCode` — `codeHash`, `clientId`, `userId`, `redirectUri`, `scopes`, `expiresAt`, `codeChallenge`, `codeChallengeMethod`, `nonce`, `authTime`, `used`, `isExpired()`, `markUsed()`.
- `AccessToken` — `tokenHash`, `clientId`, `userId`, `scopes`, `expiresAt`, `createdAt`, `tokenType`, `jti`, `familyId`, `revoked`, `isUsable()`, `revoke()`, `subject()`.
- `RefreshToken` — `tokenHash`, `clientId`, `userId`, `scopes`, `expiresAt`, `createdAt`, `familyId`, `parentTokenHash`, `revoked`, `authTime`.

Хранилища (`Renesans\OAuth2\Server\Store`): интерфейсы `ClientStoreInterface`, `AuthorizationCodeStoreInterface`, `AccessTokenStoreInterface`, `RefreshTokenStoreInterface`; in-memory реализации с TTL-очисткой по часам (`?Closure $clock`): `InMemoryClientStore` (`addClient`/`save`/`find`), `InMemoryAuthorizationCodeStore` (`save`/`find`/`consume`/`delete`/`purge`), `InMemoryAccessTokenStore` и `InMemoryRefreshTokenStore` (`findByToken`/`findByHash`/`consumeByHash`/`revokeByToken`/`revokeByHash`/`revokeFamily`/`purge`).

Raw-коды и raw-токены наружу отдаются только один раз (в redirect/JSON-ответе), в хранилище попадают только их sha256-хеши. Поиск выполняется по хешу от предъявленного значения.

`ServerOptions` (наследник `OAuth2Options`) — readonly: `issuer`, `accessTokenTtl` (3600), `refreshTokenTtl` (2592000), `authorizationCodeTtl` (600), `enableRefreshRotation` (true), `allowedScopes`, `clock` (`Closure(): int`), `allowPlainPkce` (false), `jwtManager`, `jwtAlgorithm`, `introspectionClients`, `requiredScopes`, `introspectionAllowCrossClient` (false), `defaultScopes` ([]), `clientSecretPepper`, `requestObjectLeeway` (0), `requestObjectLifetime` (300), `deviceVerificationCsrfSecret`. Метод `now()`; невалидные TTL/issuer/scopes отклоняются `InvalidArgumentException`.

## Redis-хранилища

Для production-развёртывания доступны реализации хранилищ поверх корутинового клиента `renesans/redis`:

- `Renesans\OAuth2\Server\Store\Redis\RedisClientStore` — `ClientStoreInterface` (`save`, `addClient`, `find`, `remove`, `count`), хранит `Client` целиком: `clientId`, `name`, `secretHash`, `redirectUris`, `allowedGrantTypes`, `scopes`, `confidential`, `tokenEndpointAuthMethod`.
- `Renesans\OAuth2\Server\Store\Redis\RedisAuthorizationCodeStore` — `AuthorizationCodeStoreInterface` (`save`, `find`, `consume`, `delete`, `purge`, `count`). Код хранится по `codeHash` с PKCE/nonce/authTime/used; `consume()` атомарно (Lua) помечает код использованным и возвращает его только один раз.
- `Renesans\OAuth2\Server\Store\Redis\RedisAccessTokenStore` — `AccessTokenStoreInterface` (`save`, `findByHash`, `findByToken`, `revokeByHash`, `revokeByToken`, `revokeFamily`, `deleteByHash`, `purge`, `count`). Хранит поля модели и индекс `familyId` в Redis set для атомарного `revokeFamily()`; tombstone семейства `access_family_revoked:<familyId>` проверяется в Lua-скрипте `save()`, получает TTL (`tombstoneTtl`, по умолчанию 2592000 или срок жизни участников семейства) и очищается в `purge()`.
- `Renesans\OAuth2\Server\Store\Redis\RedisRefreshTokenStore` — `RefreshTokenStoreInterface` (`save`, `findByHash`, `findByToken`, `consumeByHash`, `revokeByHash`, `revokeByToken`, `revokeFamily`, `deleteByHash`, `purge`, `count`). Поддерживает `familyId`, `parentTokenHash`, `authTime`, ротацию; `consumeByHash()` атомарно (Lua) отзывает токен и возвращает его только один раз, `revokeFamily()` атомарно отзывает семейство и сохраняет tombstone `refresh_family_revoked:<familyId>` с TTL, `save()` отказывает в сохранении потомков отозванного семейства, `purge()` удаляет просроченные/legacy tombstone.

Настройка и пример:

```php
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\Redis\RedisAccessTokenStore;
use Renesans\OAuth2\Server\Store\Redis\RedisAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\Redis\RedisClientStore;
use Renesans\OAuth2\Server\Store\Redis\RedisRefreshTokenStore;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;

$clock = static fn (): int => time();
$redis = new RedisClient(new RedisOptions(
    host: 'redis',
    port: 6379,
    password: null,
    database: 0,
    connectTimeout: 2.0,
    commandTimeout: 5.0,
));
$prefix = 'renesans:oauth2:';

$clients = new RedisClientStore($redis, $prefix, $clock);
$codes = new RedisAuthorizationCodeStore($redis, $prefix, $clock);
$accessTokens = new RedisAccessTokenStore($redis, $prefix, $clock);
$refreshTokens = new RedisRefreshTokenStore($redis, $prefix, $clock);
$options = new ServerOptions(issuer: 'https://auth.example.com', clock: $clock);

$server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $options);

$clients->save(\Renesans\OAuth2\Server\Model\Client::confidential(
    clientId: 'web-app',
    secret: 'app-secret',
    redirectUris: ['https://client.example/callback'],
    scopes: ['openid', 'profile'],
));
```

Все операции с Redis должны выполняться внутри корутины (как и остальные хранилища `renesans/redis`). Префикс ключей по умолчанию — `renesans:oauth2:`; его можно задать в конструкторе каждому хранилищу, ключи разных префиксов не пересекаются. Ключи клиентов: `client:<clientId>`, кодов: `code:<codeHash>`, access-токенов: `access:<tokenHash>`, `access_family:<familyId>` и tombstone `access_family_revoked:<familyId>`, refresh-токенов: `refresh:<tokenHash>`, `refresh_family:<familyId>` и tombstone `refresh_family_revoked:<familyId>`.

TTL и оговорки:

- Для кодов и токенов TTL вычисляется как `expiresAt - now` по переданным часам (`?Closure $clock`, по умолчанию `time()`) и выставляется в Redis; уже истёкшие на момент `save()` записи не сохраняются.
- `find*` дополнительно проверяет сохранённый `expiresAt` по часам и удаляет истёкшие/повреждённые записи. При использовании кастомных часов, расходящихся с системным временем Redis, запись может исчезнуть в Redis раньше или позже логического времени — синхронизируйте часы приложения и Redis либо вызывайте `purge()`.
- `purge()` удаляет истёкшие и повреждённые записи, а также чистит индексы семейств (`access_family:*`, `refresh_family:*`) от отсутствующих участников. `revokeFamily()` и `deleteByHash()`/`delete()` удаляют ставшие пустыми индексы.
- `RedisClientStore` и индексы семейств не имеют TTL; для удаления клиентов используйте `remove()`.
- Ошибки Redis и некорректные операции оборачиваются в `Renesans\OAuth2\Server\Store\StoreException` (кроме невалидного пустого префикса — `InvalidArgumentException`). Повреждённые JSON-данные при чтении удаляются и трактуются как отсутствующие. Raw-токены и секреты не логируются и не сохраняются — только хеши и `secretHash`.
- `purge()`/`count()` используют `SCAN` по префиксу хранилища; на больших объёмах вызывайте их по расписанию, а не на каждый запрос.

## Resource middleware

`Renesans\OAuth2\Server\Middleware\BearerTokenMiddleware` (и алиас `ResourceServerMiddleware`) реализует `Psr\Http\Server\MiddlewareInterface`:

```php
$middleware = new BearerTokenMiddleware($accessTokens, $options, requiredScopes: ['read']);
```

- Извлекает Bearer-токен из `Authorization` (схема case-insensitive; несколько заголовков или несколько токенов — `invalid_request`).
- Нет заголовка / не Bearer / значение пустое — 401 `WWW-Authenticate: Bearer realm="api", error="invalid_request", ...`.
- Неизвестный, истёкший, отозванный токен или неверная подпись JWT — 401 `error="invalid_token"`.
- Недостаточно scopes — 403 `error="insufficient_scope"` с `scope="..."` в challenge.
- При успехе кладёт в атрибуты запроса: `AccessToken::class`, `AccessTokenContext::class`, `'oauth2.token'` (модель `AccessToken`), `'oauth2.context'` (`AccessTokenContext`: `token`, `scopes`, `userId`, `clientId`, `subject()`, `hasScope()`, `isClientCredentials()`).
- Требуемые scopes можно задать в конструкторе (`array|ScopeSet`) или опцией `requiredScopes`.

## JWT access-токены

Если в `ServerOptions` передать `jwtManager` (`Renesans\Jwt\JwtManager`) и при необходимости `jwtAlgorithm` (по умолчанию алгоритм менеджера), access-токены выпускаются как подписанные JWT (RFC 7519) вместо opaque-токенов. Claims: `sub` (userId или clientId для client_credentials), `client_id`, `scope`, `jti`, `iat`, `nbf`, `exp`, `iss`/`aud` (если задан `issuer`). Refresh-токены остаются opaque.

```php
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\HmacKey;

$jwtManager = new JwtManager(
    new HmacKey('jwt-secret', 'main'),
    new JwtOptions(issuer: 'https://auth.example.com', clock: $clock),
);

$options = new ServerOptions(
    issuer: 'https://auth.example.com',
    jwtManager: $jwtManager,
    jwtAlgorithm: 'HS256',
    clock: $clock,
);
```

Для JWT-режима хеш токена и `jti` также сохраняются в `AccessTokenStore`, поэтому работают revocation и introspection, а middleware проверяет и подпись/claims через `JwtManager`, и состояние в хранилище (отзыв). Подпись/истечение проверяет `JwtManager` (его часы должны быть синхронизированы с `ServerOptions`, например через `JwtOptions(clock: ...)`). `TokenService::resolveAccessToken()` возвращает `null` при невалидной подписи, истёкшем или отсутствующем в хранилище токене.

## ServerMetadata / discovery

`Renesans\OAuth2\Server\Support\ServerMetadata` формирует документ RFC 8414: `issuer`, `authorization_endpoint`, `token_endpoint`, опциональные `revocation_endpoint`, `introspection_endpoint`, `jwks_uri`, `scopes_supported`, а также `response_types_supported`, `grant_types_supported`, `token_endpoint_auth_methods_supported`, `code_challenge_methods_supported`. Методы `toArray()`, `toJson()`, `toResponse()` (JSON 200 с `Cache-Control: public, max-age=3600`). Фасад `OAuth2Server::metadata(...)` создаёт объект из переданных URL.

## Исключения

`Renesans\OAuth2\Server\Exception\OAuth2Exception` (базовый, `RuntimeException`): `getError()`, `getErrorDescription()`, `getHttpStatus()`, `getHeaders()`. Подклассы: `InvalidClientException` (401 + `WWW-Authenticate: Basic`), `InvalidGrantException`, `InvalidRequestException`, `InvalidScopeException`, `UnauthorizedClientException`, `UnsupportedGrantTypeException`, `UnsupportedResponseTypeException`, `AccessDeniedException` (403), `ServerErrorException` (500). Endpoint-ы конвертируют их в JSON через `Support\ResponseFactory::oauthError()`, ошибки AuthorizationEndpoint до валидации redirect — JSON 400, после — redirect с `error`/`error_description`/`state`.

## Безопасность

- Redirect URI проверяется точным сравнением строк с зарегистрированным списком клиента; open redirect исключён, при ошибке до валидации redirect редиректа нет.
- Public-клиенты не имеют секрета и обязаны использовать PKCE; `code_challenge_method` обязателен явно, `plain` по умолчанию запрещён (`allowPlainPkce: false`); секреты confidential-клиентов хранятся как Argon2id-хеш (или legacy sha256/HMAC-SHA256 с pepper) и сравниваются constant-time; метод аутентификации сверяется с `tokenEndpointAuthMethod`.
- Device verification принимает userId только из доверенного атрибута запроса и не доверяет `user_id` из тела/query. Rate limiter по умолчанию безопасный in-memory (`InMemoryDeviceUserCodeRateLimiter`), для кластера передайте свой. CSRF/Origin fail-closed: endpoint требует настроенный `deviceVerificationCsrfSecret`/`csrfSecret` или `csrfValidator` (иначе конструктор бросает `InvalidArgumentException`, случайный per-process секрет не используется); `GET` возвращает HMAC `csrf_token` при заданном секрете; для браузерных/cookie-запросов `POST approve/deny` всегда требует валидный CSRF-токен (или `csrfValidator`), строгий same-origin `Origin`/`Referer` и при их отсутствии — `Sec-Fetch-Site: same-origin|none`; без Origin/Referer/Sec-Fetch-Site браузерный запрос отклоняется 403 (явный флаг `allowOriginlessBrowserRequests: true` только для тестов/CLI). Non-browser/device-клиенты могут использовать `csrf_token` из `GET`, `csrfValidator` или доверенный атрибут запроса `deviceVerificationVerified=true` от auth-middleware; cookie-сессия этот атрибут не обходит. Приложение также должно обеспечивать аутентификацию и явное согласие пользователя.
- Basic-credentials декодируются через url-decode; одновременно Basic и form-credentials запрещены.
- Authorization-коды одноразовые (`consume`), с TTL; refresh-токены атомарно ротируются по умолчанию (`consumeByHash`), при replay отзывается всё семейство.
- Токены генерируются через `random_bytes(32)` и base64url (`Security\TokenGenerator`); наружу raw-значение отдаётся один раз, в хранилищах только хеши.
- Ответы с токенами и ошибками сопровождаются `Cache-Control: no-store`, `Pragma: no-cache`; токены не логируются.
- Для JWT проверяется подпись и claims через `renesans/jwt` (включая `exp`, `nbf`, `iat`, `iss`), плюс состояние revoked в хранилище.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/oauth2-server/tests
docker compose exec -T php ./vendor/bin/phpunit --testsuite OAuth2Server
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/oauth2-server
```

Тесты покрывают: клиентов и scopes, PKCE (S256/plain, RFC 7636 vector), authorization code flow (happy path, неверный verifier, истёкший/повторно использованный код, несовпадение redirect_uri, привязка к клиенту, public без PKCE, Basic/url-encoded/form аутентификация, ошибки и заголовки), AuthorizationEndpoint (валидация, redirect/state/error, consent decision/deny/narrowing), refresh rotation/reuse/scope narrowing/expansion, client_credentials, revocation, introspection, Bearer middleware (валидный/невалидный/истёкший/отозванный/недостаточно scopes, 401/403 заголовки, атрибуты), JWT access-токены (выпуск/проверка/подмена/чужой ключ/отзыв/истечение), metadata и исключения.

Интеграционные тесты Redis-хранилищ (`tests/RedisOAuth2StoreTest.php`) требуют сервис `redis` из `docker-compose.yml` (переменные `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DB`, по умолчанию база 15). Каждый тест использует уникальный префикс ключей и удаляет свои ключи в `tearDown`; проверяются клиенты, коды (одноразовость, expiry, purge), access/refresh-токены (поля, отзыв, семейства, ротация/reuse, purge), реальное истечение Redis TTL, изоляция префиксов, пустые значения, повреждённые данные и ошибки подключения/команд.

## Device Authorization Grant (RFC 8628)

Новые опции `ServerOptions`: `deviceCodeTtl` (600), `devicePollingInterval` (5), `deviceVerificationUri` (по умолчанию `<issuer>/device/verify`), `allowedScopes`, `defaultScopes`. Клиент должен разрешать grant `urn:ietf:params:oauth:grant-type:device_code` в `allowedGrantTypes`.

- `Model\DeviceAuthorization` — хранимая запись: `deviceCodeHash`, `userCode`, `clientId`, `scopes`, `expiresAt`, `createdAt`, статус `pending/approved/denied`, `userId`, `approvedScopes`, `interval`, `lastPolledAt`, `denyError`; методы `approve()`, `deny()`, `recordPoll()`, `increaseInterval()`, `formattedUserCode()`.
- `Model\DeviceCode` — ответ создания: raw `deviceCode`, `userCode`, `authorization`, `expiresIn`, `interval`, `verificationUri`, `verificationUriComplete`, `toArray()`.
- `Device\DeviceAuthorizationService` — `createAuthorization(Client, ScopeSet)`, `poll(Client, rawDeviceCode)`, `consumeApproved()`, `findByUserCode()`, `approve()`, `deny()`, `normalizeUserCode()` (нормализация регистра/пробелов/дефиса, алфавит без похожих символов).
- `Device\DeviceUserCodeRateLimiterInterface` + `InMemoryDeviceUserCodeRateLimiter` — ограничитель попыток подтверждения (по умолчанию 10 попыток за 900 секунд), возвращает 429 при превышении. Если rate limiter не передан, endpoint использует безопасный in-memory экземпляр по умолчанию; для кластера передайте свой. PAR/device authorization endpoints также имеют встроенный in-memory rate limiter (60/60с) с возможностью инъекции `RateLimiterInterface`.
- `Endpoint\DeviceAuthorizationEndpoint` — `POST` form `client_id`/`scope` с аутентификацией клиента; 200 JSON `device_code`, `user_code`, `verification_uri`, `verification_uri_complete`, `expires_in`, `interval`. Raw `device_code` наружу отдаётся один раз, в store хранится только sha256-хеш.
- `Endpoint\DeviceVerificationEndpoint` — `GET ?user_code=...` возвращает минимум: `client_id`, `scope`, `status`, `expires_in` и (при заданном секрете) `csrf_token`; `POST` form `user_code`, `action=approve|deny` подтверждает/отклоняет. Пользователь должен быть аутентифицирован на уровне приложения: userId берётся только из доверенного атрибута запроса `userId` (или `user_id`), установленного вашим auth-middleware; `user_id` из query/body игнорируется. Без атрибута `POST` возвращает `401 invalid_request`. CSRF/Origin fail-closed: обязательны `deviceVerificationCsrfSecret`/`csrfSecret` или `csrfValidator` (конструктор без них бросает `InvalidArgumentException`); браузерный `POST` с cookie всегда требует валидный CSRF-токен (или callback), строгий same-origin `Origin`/`Referer`/`Sec-Fetch-Site` и не допускает отсутствие всех origin-заголовков без явного `allowOriginlessBrowserRequests` (только тесты/CLI); non-browser safe contract — валидный `csrf_token`, `csrfValidator` или доверенный атрибут `deviceVerificationVerified=true`. Неизвестный/истёкший код — `invalid_request`, превышение лимита — 429.
- `TokenEndpoint` grant `urn:ietf:params:oauth:grant-type:device_code`: `authorization_pending`, `slow_down` (интервал увеличивается на 5 секунд и сохраняется), `access_denied`, `expired_token`, `invalid_grant`; после approval одноразово выдаёт access/refresh (refresh — если разрешён клиенту). Коды ошибок также доступны как `AuthorizationPendingException`, `SlowDownException`, `ExpiredTokenException`, `AccessDeniedException`.
- `Store\DeviceCodeStoreInterface` + `InMemoryDeviceCodeStore` / `Redis\RedisDeviceCodeStore` (`save`, `findByDeviceCodeHash`, `findByUserCode`, `consumeByDeviceCodeHash`, `deleteByDeviceCodeHash`, `deleteByUserCode`, `purge`, `count`; ключи Redis `device:<hash>` и `device_user:<userCode>`).

```php
$deviceEndpoint = $server->deviceAuthorizationEndpoint();
$verification = $server->deviceVerificationEndpoint(
    new InMemoryDeviceUserCodeRateLimiter(),
    csrfSecret: 'replace-with-shared-secret-from-secrets-manager',
); // без secret/csrfValidator конструктор fail-closed
$service = $server->deviceAuthorizationService();
$deviceCodes = $server->deviceCodes();
```

## Pushed Authorization Requests (RFC 9126)

- `Model\PushedAuthorizationRequest` — `requestUri`, `clientId`, `parameters` (`array<string,string>`), `expiresAt`, `createdAt`, `isExpired()`.
- `Store\PushedAuthorizationRequestStoreInterface` + `InMemoryPushedAuthorizationRequestStore` / `Redis\RedisPushedAuthorizationRequestStore` (`save`, `find`, `consume` одноразово, `delete`, `purge`, `count`; в Redis ключ по sha256 `par:<hash>`).
- `Endpoint\PushedAuthorizationEndpoint` — `POST` form с аутентификацией клиента; проверяет `client_id`, `response_type=code`, точный `redirect_uri`, scope, PKCE (для public обязателен), `response_mode`, `dpop_jkt`; запрещает вложенный `request_uri`; возвращает 201 JSON `{"request_uri":"urn:ietf:params:oauth:request_uri:...","expires_in":90}`. TTL задаётся `ServerOptions::$pushedAuthorizationRequestTtl` (90). Ограничен rate limiter (60/60с по клиенту по умолчанию).
- `AuthorizationEndpoint` принимает `request_uri`: запрос содержит только `client_id` и `request_uri` (смешивание с другими параметрами запрещено), проверяет привязку `client_id`, одноразово потребляет запись, TTL проверяется; повтор/истечение/чужой клиент — JSON 400 `invalid_request`. Опция `requirePushedAuthorizationRequests` доступна на `ServerOptions` и `Client` (`Client::confidential/public(..., requirePushedAuthorizationRequests: true)`), при включении обычный authorization request отклоняется.
- `OAuth2Server::pushedAuthorizationEndpoint()` / `pushedAuthorizationRequests()`.

```php
$clients->addClient(Client::confidential(
    clientId: 'web-app',
    secret: 'app-secret',
    redirectUris: ['https://client.example/callback'],
    scopes: ['openid', 'profile'],
    allowedGrantTypes: ['authorization_code', 'refresh_token'],
    requirePushedAuthorizationRequests: true,
));

$pushed = $server->pushedAuthorizationEndpoint();
$auth = $server->authorizationEndpointWithDecision($decision);
```

## DPoP (RFC 9449)

- `Dpop\DpopKeyThumbprint` — канонический RFC 7638 thumbprint `jkt` из публичного JWK (RSA/EC/OKP), `isValid()`, `accessTokenHash(Algorithm, token)`.
- `Dpop\DpopProof` — парсинг и проверка compact JWT: `typ=dpop+jwt`, только асимметричные `ES256/ES384/ES512/RS256/RS384/RS512/EdDSA`, запрет `none`/HMAC, встроенный публичный `jwk` без приватных параметров, проверка подписи, `htm`, `htu` без query/fragment с нормализацией схемы/хоста/портов/пути, `iat` в окне leeway (по умолчанию 300 секунд через `dpopProofLifetime`), `jti`, опциональных `nonce` и `ath`; `DpopProof::verify(...)` и `DpopProof::normalizeHtu()`.
- `Dpop\DpopReplayStoreInterface` + `InMemoryDpopReplayStore` / `Redis\RedisDpopReplayStore` — одноразовость `jti` (`consume`, `purge`, `count`).
- `Dpop\DpopProofVerifier` — проверка заголовка `DPoP` запроса (ровно один заголовок), replay-protection, биндинг к ключу и access token.
- `TokenEndpoint` принимает необязательный заголовок `DPoP` для всех grants: выпускает `token_type: "DPoP"`, сохраняет `dpopJkt` в `AccessToken`/`RefreshToken`/`AuthorizationCode`, JWT access-токен получает `cnf.jkt`; для refresh обязан совпадать ключ исходного refresh-токена, для authorization_code — `dpop_jkt`, переданный в authorization request; ошибки — `invalid_dpop_proof`.
- `Middleware\DpopTokenMiddleware` (алиас `DpopResourceServerMiddleware`) и `OAuth2Server::dpopMiddleware($requiredScopes)`: требует `Authorization: DPoP <token>` и `DPoP` proof с `ath`, проверяет привязку `cnf.jkt`, отклоняет `Bearer` для DPoP-bound токена, возвращает атрибуты `AccessToken`, `AccessTokenContext`, `'oauth2.token'`, `'oauth2.context'`, `'oauth2.dpop_jkt'`; ошибки 401/403 с `WWW-Authenticate: DPoP ...`.
- `BearerTokenMiddleware` отклоняет DPoP-bound access-токены (требуется DPoP scheme). `IntrospectionEndpoint` отражает `cnf.jkt`.

```php
$tokenEndpoint = $server->tokenEndpoint();
$middleware = $server->dpopMiddleware(['read']);
$replayStore = new InMemoryDpopReplayStore($clock);
```

## JAR / JARM (RFC 9101 / RFC 9205)

- `Authorization\RequestObjectValidator` — проверка подписанного `request` JWT: `typ` (`oauth-authz-req+jwt`/`JWT`), только асимметричные алгоритмы, ключи клиента из `Client::$jwks` (без ключей — отказ), `iss == client_id`, `client_id == client_id`, `aud` содержит issuer или authorization endpoint, `exp`/`iat`/`nbf` с leeway, запрет вложенных `request`/`request_uri`, одноразовость `jti` через replay store, извлечение authorization-параметров.
- `AuthorizationEndpoint` принимает `request` JWT (query содержит только `client_id` и `request`; смешивание с `request_uri` или другими параметрами запрещено). `request` и `request_uri` одновременно — `invalid_request`.
- `Authorization\JarmResponder` и параметр `response_mode` в `AuthorizationEndpoint`/`AuthorizationRequest`: поддержаны `query`, `fragment`, `form_post`, `query.jwt`, `fragment.jwt`, `form_post.jwt`, `jwt` (алиас `fragment.jwt`). JWT-режимы подписываются `ServerOptions::$authorizationResponseJwtManager` (алгоритм `authorizationResponseSigningAlgorithm`, TTL `authorizationResponseTtl`) и содержат `iss`, `aud`, `iat`, `exp`, `code`/`error`, `error_description`, `state`; доставка через `?response=`, `#response=`, HTML auto-submit form `name="response"`. `Authorization\AuthorizationResponse` расширена поддержкой HTML/form_post (`htmlBody`, `status`, `headers`) без ломки прежних `location`-ответов.
- Metadata `Support\ServerMetadata` и `OAuth2Server::metadata(...)`: `pushed_authorization_request_endpoint`, `require_pushed_authorization_requests`, `device_authorization_endpoint`, `device_verification_endpoint`, `grant_types_supported` (включая device code), `response_modes_supported`, `request_parameter_supported`, `request_uri_parameter_supported`, `authorization_signing_alg_values_supported`, `dpop_signing_alg_values_supported`. Метаданные отражают фактическую конфигурацию: `plain` PKCE рекламируется только при `allowPlainPkce: true`, JARM-modes и `authorization_signing_alg_values_supported` — только при настроенном `authorizationResponseJwtManager`, `request_*_parameter_supported` — только при явном включении.

```php
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;

$options = new ServerOptions(
    issuer: 'https://auth.example.com',
    clock: $clock,
    authorizationResponseJwtManager: $jarmJwtManager,
    authorizationResponseSigningAlgorithm: 'RS256',
    dpopProofLifetime: 300,
);

$metadata = $server->metadata(
    'https://auth.example.com',
    'https://auth.example.com/authorize',
    'https://auth.example.com/token',
    pushedAuthorizationEndpoint: 'https://auth.example.com/par',
    deviceAuthorizationEndpoint: 'https://auth.example.com/device',
    authorizationSigningAlgValues: ['RS256'],
);
```

## Advanced tests

Помимо прежних тестов добавлены `DeviceAuthorizationFlowTest`, `PushedAuthorizationFlowTest`, `DpopFlowTest`, `JarJarmFlowTest`, `FuzzSecurityTest` (детерминированный fuzz парсеров form/query, base64url/PKCE, JWT/JWKS, DPoP/JAR, AuthorizationEndpoint; проверки отсутствия warnings и security-инвариантов) и `RedisAdvancedStoreTest` (Redis Device/PAR/DPoP replay stores).
