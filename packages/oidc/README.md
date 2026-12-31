# Renesans OIDC

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Пакет `renesans/oidc` реализует OpenID Connect поверх `renesans/oauth2-server`, `renesans/oauth2-client` и `renesans/jwt`:

- Relying Party (клиент OIDC): discovery, authorization code flow с PKCE/state/nonce, проверка ID Token по JWKS, UserInfo, refresh token, end session.
- OpenID Provider (сервер OIDC): discovery, JWKS, UserInfo, выпуск ID Token, интеграция с `OAuth2Server` через `IdTokenProviderInterface`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/oidc":"0.1.0"}}}'
composer require renesans/oidc:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6, `ext-openssl`, `ext-sodium`, `renesans/http-client`, `renesans/network-policy` (общая SSRF-политика IP-адресов) и PSR-18 `ClientInterface` для HTTP-запросов клиента и сервера.

## Relying Party

### Настройка и discovery

```php
use Renesans\Http\Message\Response;
use Renesans\Oidc\Client\InMemoryDiscoveryCache;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\OidcOptions;

$options = new OidcOptions(
    issuer: 'https://auth.example.com',
    clientId: 'web-app',
    clientSecret: 'app-secret',
    redirectUri: 'https://app.example.com/callback',
    scopes: ['openid', 'profile', 'email'],
    postLogoutRedirectUri: 'https://app.example.com/logout',
    // allowInsecureHttp: true,                 // только для localhost/тестов (http:// loopback)
    // allowedEndpointHosts: ['api.example.com'], // если discovery использует другой хост для endpoint-ов
);

$client = new OidcClient($options, $httpClient);
```

Конструктор `OidcClient`:

```php
new OidcClient(
    OidcOptions $options,
    ClientInterface $httpClient,
    ?OAuth2Client $oauth2Client = null,
    ?DiscoveryClient $discovery = null,
    ?OidcAuthorizationStateStoreInterface $stateStore = null,
    ?JwksProviderInterface $jwksFetcher = null,
    ?Closure $clock = null,
    bool $allowUnsafeRedirectingClient = false,
);
```

Discovery выполняется через `GET ${issuer}/.well-known/openid-configuration` (`DiscoveryClient` / `OidcDiscovery`). Поддерживаются:

- `DiscoveryCacheInterface`, `InMemoryDiscoveryCache` и `RedisDiscoveryCache` (TTL, инъекция часов;
  оба кеша policy-aware через `PolicyAwareDiscoveryCacheInterface::getForPolicy()`, а прямой
  `get()` валидирует запись под безопасную политику);
- проверка точного `issuer` и обязательных полей (`authorization_endpoint`, `token_endpoint`, `jwks_uri`, `response_types_supported` с `code`, `subject_types_supported`, `id_token_signing_alg_values_supported`);
- HTTPS обязателен для `issuer` и всех endpoint-ов (`authorization`, `token`, `jwks`, `userinfo`, `revocation`, `end_session`, `introspection`, PAR, device), а endpoint-ы не могут содержать userinfo/fragment. Исключение для локальной разработки/тестов — явный флаг `OidcOptions(allowInsecureHttp: true)` (или параметр `DiscoveryClient`), который разрешает `http://` **только** для loopback-хостов (`localhost`, `*.localhost`, `127.0.0.0/8`, `::1`); для remote `http://` флаг не помогает;
- хосты endpoint-ов должны совпадать с хостом `issuer` либо входить в явный allowlist `OidcOptions(allowedEndpointHosts: ['api.example.com', '*.cdn.example.com'])` (также параметр `ProviderMetadata::fromArray()` / `DiscoveryClient`); иначе discovery/metadata отклоняются с `DiscoveryException`;
- инъекция готового `ProviderMetadata` в `DiscoveryClient` или через кеш для тестов;
- SSRF/redirect-политика: `OidcClient`, `TokenClient`, `DiscoveryClient`, `JwksFetcher` принимают
  `Renesans\Http\Client\HttpClient` (оборачивается с `followRedirects=false`, `maxRedirects=0` и
  `addressFilter`, разрешающим только глобальный unicast; loopback — только при `allowInsecureHttp`),
  собственный PSR-18-клиент, реализующий одновременно `Renesans\Oidc\Client\NonRedirectingHttpClientInterface`
  и `Renesans\Oidc\Client\AddressFilteringHttpClientInterface` (в него через `withAddressFilter()` передаётся
  фильтр адресов `EndpointAddressPolicy`; маркера `NonRedirectingHttpClientInterface` без фильтра
  недостаточно), либо явный dev opt-in `allowUnsafeRedirectingClient: true`; любые 3xx от endpoint-ов
  (discovery/token/JWKS/UserInfo) отклоняются без перехода по `Location` и без повторной отправки
  `client_secret`/`code`/токенов; повторная обёртка уже обёрнутого транспорта не ослабляет
  политику (`allowInsecureHttp` может только ужесточаться `true` → `false`);
- cached/injected metadata перевалидируется под запрошенный `issuer` и текущие опции
  (`allowedEndpointHosts`, `allowInsecureHttp`); несовпадение инвалидирует запись кеша
  (`delete()`), после чего выполняется свежий discovery;
- `getDiscovery()`, `refreshDiscovery()`, `clearJwksCache()`, `OidcException`/`DiscoveryException`.

### Authorization flow

```php
$auth = $client->createAuthorizationUrl(state: $savedState);
header('Location: ' . $auth->url);
exit;
```

`createAuthorizationUrl(?array $scopes = null, ?string $state = null, ?bool $usePkce = null, ?string $nonce = null, ?array $extraParams = [])` возвращает `OidcAuthorizationRequest` (`url`, `state`, `nonce`, `codeVerifier`, `codeChallenge`, `scopes`, `redirectUri`). Метод:

- добавляет `openid` в scopes, если его нет;
- генерирует `state`, `nonce` и PKCE `code_challenge`/`code_challenge_method=S256`;
- сохраняет состояние в `OidcAuthorizationStateStoreInterface` (TTL 600 секунд, one-time consume, nonce, verifier, redirectUri, scopes, maxAge);
- не позволяет `extraParams` перезаписать обязательные параметры.

На callback:

```php
$result = $client->exchangeAuthorizationCode($_GET['code'], $_GET['state']);
$claims = $result->claims;
$token = $result->token;

$userinfo = $client->fetchUserInfo($token);

$refreshed = $client->refreshToken($token);

$logoutUrl = $client->buildEndSessionUrl($result->idToken(), null, 'logout-state');
```

- `exchangeAuthorizationCode()` проверяет state, обменивает code на token endpoint (client auth `client_secret_basic`, `client_secret_post` или `none` + `code_verifier`), требует `id_token`, валидирует его и возвращает `OidcAuthenticationResult` (`token`, `claims`, `userinfo`). `OidcToken` содержит `accessToken`, `refreshToken`, `idToken`, `claims`/`idTokenClaims`, `tokenType`, `expiresAt`, `scopes`, `userinfo`, `rawResponse`.
- `fetchUserInfo(OidcToken|string $accessToken, ?string $expectedSubject = null)` отправляет Bearer-запрос на `userinfo_endpoint`, проверяет HTTP/JSON-ошибки; если ожидаемый subject известен, `sub` обязателен и сверяется constant-time, при отсутствии/несовпадении бросается `UserInfoException`.
- `refreshToken(OidcToken $token)` использует refresh grant. Если вернулся новый `id_token`, он валидируется без требования `nonce` (nonce не ожидается при refresh), с проверкой `iss`/`aud`/`exp`/`sub` и `at_hash`; при отсутствии нового `id_token` сохраняются прежние ID Token и claims.
- `buildEndSessionUrl()` строит URL из `end_session_endpoint` с `id_token_hint`, `post_logout_redirect_uri`, `state`; возвращает `null`, если endpoint не объявлен.

### Discovery, JWKS, UserInfo

`JwksFetcher` (реализует `JwksProviderInterface`) загружает `jwks_uri` через защищённый PSR-18-клиент (см. SSRF/redirect-политику выше; конструктор также принимает `allowInsecureHttp`, `allowUnsafeRedirectingClient` и `refreshCooldownSeconds` со значением по умолчанию 30), отклоняет 3xx, парсит `JwkSet` и кеширует ключи с TTL. При неизвестном `kid` выполняется одно принудительное обновление JWKS, после чего повторные принудительные обновления ограничиваются cooldown-интервалом: в пределах окна возвращается закешированный набор ключей без HTTP-запроса и токен с неизвестным `kid` отклоняется, поэтому storm с рандомными `kid` не вызывает запросы к JWKS на каждый запрос. После cooldown (или сброса кеша через `clearJwksCache()`) новый `kid` подхватывается легитимно. Cooldown хранится в `InMemoryJwksCache`/`RedisJwksCache` через опциональный `JwksRefreshThrottleInterface` (в Redis — атомарно через Lua, общий для нескольких процессов/экземпляров fetcher), для сторонних кешей используется локальный fallback. Неудачная попытка принудительного обновления также учитывается в cooldown. Кеш сбрасывается через `clearJwksCache()`.

### Redis-хранилища

Для production предусмотрены `RedisOidcAuthorizationStateStore`, `RedisDiscoveryCache` и `RedisJwksCache`
(на базе `renesans/redis`). Все принимают `RedisClient`, конфигурируемый префикс, часы и TTL (где применимо).

```php
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\RedisDiscoveryCache;
use Renesans\Oidc\Client\RedisJwksCache;
use Renesans\Oidc\Client\RedisOidcAuthorizationStateStore;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;

$redis = new RedisClient(new RedisOptions(host: 'redis', port: 6379, database: 15));
$clock = static fn (): int => time();

$stateStore = new RedisOidcAuthorizationStateStore(
    $redis,
    'app:oidc:state:',
    encryptionKey: 'replace-with-secret-from-secrets-manager',
    clock: $clock,
);
$discovery = new DiscoveryClient(
    $httpClient,
    new RedisDiscoveryCache($redis, 'app:oidc:discovery:', $clock, ttlSeconds: 3600),
    $clock,
);
$jwksFetcher = new JwksFetcher(
    $httpClient,
    $clock,
    ttlSeconds: 3600,
    cache: new RedisJwksCache($redis, 'app:oidc:jwks:', $clock, ttlSeconds: 3600),
);

$client = new OidcClient(
    $options,
    $httpClient,
    discovery: $discovery,
    stateStore: $stateStore,
    jwksFetcher: $jwksFetcher,
    clock: $clock,
);
```

* `RedisOidcAuthorizationStateStore implements OidcAuthorizationStateStoreInterface`: JSON-сериализация
  `OidcAuthorizationState` (включая `maxAge`) с AEAD-шифрованием через `encryptionKey` (`renesans/encryption`,
  fail-closed по умолчанию; `allowPlaintext: true` — явный небезопасный opt-in), TTL до `expiresAt`, атомарный одноразовый `consume()` через Lua
  `GET`+`DEL` (повторный/истёкший/повреждённый state возвращает `null`), `cleanup()` удаляет истёкшие и
  повреждённые ключи префикса (по умолчанию `renesans:oidc:state:`).
* `RedisDiscoveryCache implements DiscoveryCacheInterface, PolicyAwareDiscoveryCacheInterface`: хранит `ProviderMetadata` в JSON с `expiresAt` и отклоняет запись, если её `issuer` не совпадает с запрошенным ключом,
  `get()`/`set()`/`delete()` и дополнительный `clear()` (удаляет ключи только своего префикса, по умолчанию
  `renesans:oidc:discovery:`). Валидированный `ProviderMetadata` кешируется по политике и возвращается без повторного парсинга на каждый `get()`. TTL берётся из `expiresAt` либо из `ttlSeconds` (по умолчанию 3600).
  Поля политики, сохранённые в записи (`allowed_endpoint_hosts`/`allow_insecure_http`), не считаются доверенными:
  `get()` по умолчанию валидирует запись под безопасную политику (endpoint-ы только на хосте issuer, без
  `http://`), а `getForPolicy($issuer, $allowedEndpointHosts, $allowInsecureHttp, ?$now)` — под текущие опции
  вызывающего; несовпадающая/отравленная запись удаляется и возвращается `null`. `DiscoveryClient` автоматически
  использует `getForPolicy()` для policy-aware кешей (`RedisDiscoveryCache`, `InMemoryDiscoveryCache`), поэтому
  расширенный `allowed_endpoint_hosts` из кеша не может обойти текущие опции. При прямом использовании кеша
  передавайте актуальную политику в `getForPolicy()`, а не полагайтесь на `get()` для конфигураций с
  `allowedEndpointHosts`/`allowInsecureHttp`.
* `JwksCacheInterface` + `InMemoryJwksCache`/`RedisJwksCache`: заменяемый кеш JWKS; `JwksFetcher` принимает его
  четвёртым аргументом конструктора (`?JwksCacheInterface $cache = null`), сохраняя обратную совместимость.
  `RedisJwksCache` (префикс `renesans:oidc:jwks:`) сериализует публичные ключи с `kid` и (если он задан в ключе/исходном JWKS) `alg`, не добавляя дефолтный `alg`, хранит TTL, проверяет `jwks_uri` записи и разделяет записи по `jwks_uri` (то есть по issuer), возвращает кешированный `KeySet` без пересоздания на каждый `get()`, поддерживает `delete()`/`clear()`. При неизвестном `kid`
  `IdTokenValidator` вызывает `getKeys($jwksUri, true)`, что выполняет force-refresh и перезаписывает Redis-кеш,
  но не чаще чем раз в `refreshCooldownSeconds` (по умолчанию 30 секунд): cooldown-ключ хранится в Redis и
  резервируется атомарно, поэтому несколько процессов не устраивают параллельный storm; `delete()`/`clear()`
  сбрасывают и cooldown. Проверка `forceRefresh` и очистка доступны также через `JwksFetcher::getKeys($uri, true)`
  и `clearCache()`; `refreshCooldownSeconds: 0` отключает ограничение.

## OpenID Provider

### Настройка

```php
use Renesans\Jwt\Algorithm;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\Oidc\Provider\InMemoryUserInfoProvider;
use Renesans\Oidc\Provider\OidcProvider;
use Renesans\Oidc\Provider\OidcProviderOptions;

$providerOptions = new OidcProviderOptions(
    issuer: 'https://auth.example.com',
    idTokenManager: new JwtManager(new KeySet([$rsaKey]), new JwtOptions(algorithm: Algorithm::RS256)),
    userInfoProvider: new InMemoryUserInfoProvider([
        'user-1' => ['name' => 'Alice', 'email' => 'alice@example.com'],
    ]),
    jwksKeys: new KeySet([$rsaKey]),
    signingAlgorithm: 'RS256',
);

// или кратко из одного ключа:
$providerOptions = OidcProviderOptions::fromKey(
    issuer: 'https://auth.example.com',
    key: $rsaKey,
    userInfoProvider: $userInfoProvider,
    signingAlgorithm: 'RS256',
);

$provider = new OidcProvider($providerOptions);

$oauth2Options = new ServerOptions(
    issuer: 'https://auth.example.com',
    allowedScopes: ['openid', 'profile', 'email'],
    idTokenProvider: $provider->idTokenProvider(),
);

$oauth2Server = new OAuth2Server(
    $clients,
    $codes,
    $accessTokens,
    $refreshTokens,
    $oauth2Options,
);

$authorizationEndpoint = $oauth2Server->authorizationEndpointWithDecision($decision);
$tokenEndpoint = $oauth2Server->tokenEndpoint();
$discoveryHandler = $provider->discoveryHandler();
$jwksHandler = $provider->jwksHandler();
$userInfoHandler = $provider->userInfoHandler($accessTokens, $oauth2Options);
```

По умолчанию endpoint-ы выводятся из `issuer`: `/authorize`, `/token`, `/userinfo`, `/.well-known/jwks.json`, `/revoke`, `/introspect`, `/logout`. Их можно переопределить в `OidcProviderOptions`. Поддерживаемые алгоритмы подписи: RS256/384/512, ES256/384/512, EdDSA.

### Endpoint-ы

- `DiscoveryHandler` — `GET /.well-known/openid-configuration`, `application/json`, `Cache-Control` из опций (`public, max-age=3600` по умолчанию), `issuer`, все endpoint-ы, `response_types_supported: ['code']`, `subject_types_supported`, `id_token_signing_alg_values_supported`, `scopes_supported`, `token_endpoint_auth_methods_supported`, `code_challenge_methods_supported`, `claims_supported`.
- `JwksHandler` — `GET/HEAD .well-known/jwks.json`, публичные ключи RSA/EC/Ed25519 (`kty`, `use: sig`, `alg`, `kid`, `n/e`, `crv/x/y`), без приватных параметров; поддерживает `ETag`/`If-None-Match` (304).
- `InMemoryUserInfoProvider` — хранит пользователей в памяти; `getClaims()` фильтрует claims по запрошенным scopes (OIDC Core 5.4): всегда возвращает гарантированный `sub`, `openid` не открывает дополнительные claims, `profile` — `name`, `family_name`, `given_name`, `middle_name`, `nickname`, `preferred_username`, `profile`, `picture`, `website`, `gender`, `birthdate`, `zoneinfo`, `locale`, `updated_at`; `email` — `email`, `email_verified`; `phone` — `phone_number`, `phone_number_verified`; `address` — `address`. Нестандартные claims можно привязать к своим scope через второй аргумент конструктора `array<string, list<string>> $scopeClaims`; иначе они не возвращаются.
- `UserInfoHandler` — `GET` и `POST` (Bearer header или `access_token` в form body для POST), проверяет access token через `TokenService`, требует scope `openid` (иначе 403 `insufficient_scope`), возвращает claims провайдера с гарантированным `sub`, ошибки 401/403 с `WWW-Authenticate: Bearer`, `Cache-Control: no-store`.
- `IdTokenIssuer` / `OidcTokenService` — `issue(string $subject, string $clientId, array $scopes, ?string $nonce = null, ?string $accessToken = null, ?int $authTime = null, array $extraClaims = []): string`. Выпускает `iss`, `sub`, `aud`, `iat`, `exp`, `auth_time`, `nonce`, `at_hash` (если передан access token), пользовательские `extraClaims` (стандартные claims защищены от перезаписи) и подписывает через `JwtManager` (header `alg`, `typ`, `kid`).

### Интеграция с OAuth2Server

В `renesans/oauth2-server` добавлен обратно-совместимый хук:

- интерфейс `Renesans\OAuth2\Server\Token\IdTokenProviderInterface` с методами `issueForAuthorizationCode(AuthorizationCode $code, string $accessToken, array $context = []): ?string` и `issueForRefresh(RefreshToken $refreshToken, string $accessToken, array $context = []): ?string`;
- опция `OAuth2Options::$idTokenProvider` и метод `withIdTokenProvider()`;
- `TokenService::issueIdTokenForAuthorizationCode()` / `issueIdTokenForRefresh()`;
- `TokenEndpoint` добавляет `id_token` в JSON-ответ, если провайдер вернул непустую строку.

`OidcIdTokenProvider` реализует хук: ID Token выпускается для `authorization_code` и `refresh_token`, если в scope есть `openid`. При `authorization_code` используются `nonce` и `authTime` из `AuthorizationCode`; при refresh — без `nonce`. `OidcProvider::idTokenProvider()` возвращает готовый провайдер, `oauth2OptionsWithIdToken($options)` и `serverOptions()` помогают собрать `ServerOptions`.

## Security / Claims

Проверка ID Token в `OidcClient`:

- подпись проверяется через `JwtManager` с ключами из JWKS (`jwks_uri`) и кешем с TTL; при неизвестном `kid` — одно обновление JWKS с cooldown/троттлингом против kid-storm (по умолчанию не чаще раза в 30 секунд на `jwks_uri`);
- запрещены `alg=none`, HMAC-алгоритмы с публичным JWKS, алгоритмы вне `id_token_signing_alg_values_supported`;
- поддерживаются RS/ES/EdDSA;
- `iss` — точное совпадение с нормализованным issuer;
- `aud` — строка или массив, должен содержать `client_id`; при нескольких audience обязателен `azp == client_id`; если `azp` присутствует, он всегда должен совпадать;
- `exp`, `iat`, `nbf` проверяются с leeway (`leewaySeconds`, по умолчанию 30);
- `nonce` — exact constant-time сравнение с сохранённым значением (кроме refresh, где nonce не ожидается);
- `sub` — непустая строка;
- `at_hash` (по `access_token`) и `c_hash` (по `code`) — left half base64url SHA-256/384/512 согласно `alg`, если claim присутствует;
- при `max_age` требуется `auth_time` и проверяется свежесть аутентификации;
- `state` хранится в `OidcAuthorizationStateStoreInterface`, одноразовый, с TTL.

Исключения: `OidcException` (базовое), `InvalidConfigurationException`, `DiscoveryException`, `JwksException`, `InvalidIdTokenException`, `InvalidStateException`, `OidcProviderException`, `UserInfoException`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/oidc/tests
docker compose exec -T php ./vendor/bin/phpunit --testsuite Oidc
docker compose exec -T php ./vendor/bin/phpunit packages/oauth2-server/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/oidc packages/oauth2-server
```

Тесты Redis-хранилищ (`RedisAuthorizationStateStoreTest`, `RedisDiscoveryCacheTest`, `RedisJwksCacheTest`)
используют реальный сервис `redis` (по умолчанию `REDIS_HOST=redis`, `REDIS_PORT=6379`, `REDIS_DB=15`),
уникальный префикс на тест и очищают ключи после выполнения.

Тесты покрывают discovery/кеш/ошибки, построение authorization URL и состояние, валидацию ID Token для RS256/ES256/EdDSA (подпись, claims, хеши, max_age, refresh JWKS, alg confusion), UserInfo, refresh, end session, провайдерские Discovery/JWKS/UserInfo/IdTokenIssuer и end-to-end authorization code flow с `OAuth2Server` для конфиденциального и публичного (PKCE) клиентов.

## Advanced OAuth2/OIDC flows (PAR, JARM, DPoP, device)

### Provider metadata и discovery

`ProviderMetadata` и `DiscoveryHandler` расширены полями:

- `pushed_authorization_request_endpoint` (`https://issuer/par` по умолчанию в `OidcProviderOptions`, переопределяется `pushedAuthorizationEndpoint`);
- `device_authorization_endpoint` (`/device`), `device_verification_endpoint` (`/device/verify`);
- `grant_types_supported` включает `urn:ietf:params:oauth:grant-type:device_code`;
- `response_modes_supported`: `query`, `fragment`, `form_post`, `query.jwt`, `fragment.jwt`, `form_post.jwt`, `jwt`;
- `request_parameter_supported`, `request_uri_parameter_supported` (явные опции `OidcProviderOptions`, по умолчанию false), `require_pushed_authorization_requests` (опция `requirePushedAuthorizationRequests` / `ServerOptions`), `code_challenge_methods_supported` (`plain` только при `allowPlainPkce: true`), `response_modes_supported` и `authorization_signing_alg_values_supported` (JWT modes только при настроенном JARM-менеджере);
- `authorization_signing_alg_values_supported`, `dpop_signing_alg_values_supported` (`ES256/384/512`, `RS256/384/512`, `EdDSA`).

`ProviderMetadata` предоставляет свойства `pushedAuthorizationEndpoint`, `deviceAuthorizationEndpoint`, `grantTypesSupported`, `responseModesSupported`, `requestParameterSupported`, `requestUriParameterSupported`, `requirePushedAuthorizationRequests`, `authorizationSigningAlgValuesSupported`, `dpopSigningAlgValuesSupported`, а также `supportsResponseMode()` / `supportsGrantType()`. Discovery-поля сохраняются в `toArray()`.

### Клиент OIDC (`OidcClient`)

- `OidcOptions::$dpopKey` (`Renesans\Jwt\Key\KeyInterface`) включает DPoP: `createAuthorizationUrl()` добавляет `dpop_jkt`, `TokenClient` прикрепляет `DPoP` proof к token/PAR-запросам, `fetchUserInfo()` для `token_type=DPoP` отправляет `Authorization: DPoP <token>` и proof с `ath`. `OidcToken::$tokenType` сохраняет `DPoP`.
- PAR helpers: `pushAuthorizationRequest(array $authorizationParams): PushedAuthorizationRequest` (использует `pushed_authorization_request_endpoint` из discovery) и `createPushedAuthorizationRequest(?array $scopes = null, ?string $state = null, ?bool $usePkce = null, ?string $nonce = null, ?array $extraParams = []): PushedAuthorizationRequest` (сохраняет state и возвращает `authorizationUrl` с `client_id`/`request_uri`). Если провайдер рекламирует `require_pushed_authorization_requests`, `createAuthorizationUrl()` автоматически отправляет PAR и возвращает URL с `request_uri`.
- JARM: `verifyJarmResponse(string $jwt): \Renesans\OAuth2\Client\JarmResponse` проверяет подпись по JWKS из discovery (`jwks_uri`), `typ=oauth-authz-resp+jwt`, `iss`, `aud`, `exp`/`iat`/`nbf` с `leewaySeconds`, запрет одновременных `code` и `error`; при неизвестном `kid` выполняет однократный force-refresh JWKS с cooldown, сбрасывает state только после успешного обмена.
- `createAuthorizationUrl(..., extraParams: ['response_mode' => 'query.jwt'])` позволяет запросить подписанный JARM-ответ; обработка `query.jwt`/`fragment.jwt`/`form_post.jwt`/`jwt` обеспечивается `oauth2-server`.

```php
$options = new OidcOptions(
    issuer: 'https://auth.example.com',
    clientId: 'web-app',
    clientSecret: 'app-secret',
    redirectUri: 'https://app.example.com/callback',
    dpopKey: $ecKey,
);
$client = new OidcClient($options, $httpClient);

$pushed = $client->createPushedAuthorizationRequest(state: 'state-1', nonce: 'nonce-1');
header('Location: ' . $pushed->authorizationUrl);

$jarm = $client->verifyJarmResponse($responseJwt);
$result = $client->exchangeAuthorizationCode((string) $jarm->code, (string) $jarm->state);
$userinfo = $client->fetchUserInfo($result->token);
```

### Провайдер OIDC (`OidcProvider`)

- `DiscoveryHandler` возвращает новые поля metadata, совместимые с `ProviderMetadata`.
- `OidcIdTokenProvider`/`IdTokenIssuer`: если token endpoint передал контекст `dpopJkt`, ID Token дополнительно содержит claim `cnf: {"jkt": "..."}` (при наличии `openid` scope).
- `UserInfoHandler` поддерживает DPoP-bound access-токены: принимает `Authorization: DPoP <token>` вместе с `DPoP` proof (проверка `htu`/`htm`/`ath`/`jkt`/`jti` replay), отклоняет `Bearer` для DPoP-bound токена (`401 invalid_token`), отсутствующий/неверный proof — `401 invalid_dpop_proof` с `WWW-Authenticate: DPoP ...`. Для обычных Bearer-токенов поведение прежнее.
- Провайдер использует `OAuth2Server` с PAR/device/DPoP/JARM endpoint-ами, описанными в README `renesans/oauth2-server`; `OidcProviderOptions` хранит `pushedAuthorizationEndpoint`, `deviceAuthorizationEndpoint`, `deviceVerificationEndpoint`, `requirePushedAuthorizationRequests`, `allowPlainPkce`, `authorizationResponseJwtManager`, `requestParameterSupported`, `requestUriParameterSupported`; `deviceVerificationEndpoint` синхронизируется с `ServerOptions::$deviceVerificationUri`, ID Token получает `c_hash` и сохраняет исходный `auth_time` при refresh.

Тесты advanced-сценариев: `tests/Provider/AdvancedFlowsTest.php` (discovery metadata, end-to-end PKCE + PAR + DPoP + JARM + refresh + UserInfo, отклонение Bearer/неверного proof) и `tests/FuzzOidcTest.php` (детерминированный fuzz `ProviderMetadata`, `OidcOptions`, `JwksFetcher` и `IdTokenValidator`).
