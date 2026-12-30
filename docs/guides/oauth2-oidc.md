# OAuth 2.0 и OpenID Connect

Пакеты: [`renesans/oauth2-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/oauth2-server/README.md),
[`renesans/oauth2-client`](https://github.com/ivlev-dev/renesans/blob/main/packages/oauth2-client/README.md),
[`renesans/oidc`](https://github.com/ivlev-dev/renesans/blob/main/packages/oidc/README.md),
[`renesans/jwt`](https://github.com/ivlev-dev/renesans/blob/main/packages/jwt/README.md),
[`renesans/auth-storage`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage/README.md) и SQL-адаптеры
`renesans/auth-storage-oauth2-server`, `-oauth2-client`, `-oidc`.

## OAuth2 server

```php
<?php

declare(strict_types=1);

use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;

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
));
$clients->addClient(Client::public(
    clientId: 'spa',
    redirectUris: ['https://spa.example/callback'],
    scopes: ['read', 'write'],
    allowedGrantTypes: ['authorization_code', 'refresh_token'],
));
$clients->addClient(Client::confidential(
    clientId: 'service',
    secret: 'service-secret',
    scopes: ['read', 'write'],
    allowedGrantTypes: ['client_credentials'],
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

$authEndpoint = AuthorizationEndpoint::withDecision(
    $clients,
    $codes,
    $options,
    static function (AuthorizationRequest $request): AuthorizationRequestResult {
        return AuthorizationRequestResult::approve(
            userId: 'user-1',
            scopes: $request->scopes,
            authTime: time(),
        );
    },
);
```

Возможности:

- `authorization_code` с обязательным PKCE для public-клиентов: по умолчанию разрешён только
  `S256`, `plain` запрещён (`allowPlainPkce: false`) и включается только явной опцией; одноразовые
  коды, точное сравнение `redirect_uri`;
- `refresh_token` с атомарной ротацией через `RefreshTokenStoreInterface::consumeByHash()` и
  отзывом всего семейства при повторном или конкурентном использовании;
- `client_credentials` только для confidential-клиентов; при отсутствии `scope` выдаётся
  пересечение `defaultScopes` (по умолчанию `[]` — least privilege) со scopes клиента;
- `RevocationEndpoint` (RFC 7009) и `IntrospectionEndpoint` (RFC 7662, deny-by-default:
  интроспекция разрешена только `client_id` из явного allowlist `introspectionClients`; если
  опция `null` или пуста — `403 unauthorized_client`; по умолчанию видны только собственные
  токены клиента, чужие требуют явный `introspectionAllowCrossClient: true`);
- `BearerTokenMiddleware` с проверкой scopes, `401`/`403` и `WWW-Authenticate`;
- опциональные JWT access-токены через `jwtManager`/`jwtAlgorithm` в `ServerOptions`;
- discovery-документ RFC 8414 (`metadata()`/`ServerMetadata`);
- device verification требует `csrf_token` для cookie-сессий (same-origin `Origin`/`Referer`),
  PAR и device endpoints имеют rate-limit 60/60с по умолчанию; `requestObjectLeeway` по умолчанию
  `0`; JARM-ответы требуют `typ`; секреты клиентов хешируются Argon2id (legacy sha256 читается),
  `tokenEndpointAuthMethod` валидируется; отзыв refresh-токена отзывает всё семейство.

В хранилище сохраняются только SHA-256 хеши кодов/токенов и `secretHash` клиентов. Production-хранилища:
`RedisClientStore`, `RedisAuthorizationCodeStore`, `RedisAccessTokenStore`, `RedisRefreshTokenStore`
или `Database*Store` из `renesans/auth-storage-oauth2-server` (namespace
`Renesans\AuthStorage\OAuth2\Server`; старые `Renesans\AuthStorage\Database*` — BC-алиасы).
JWT access-токен всё равно сохраняется в
`AccessTokenStore` (по хешу/`jti`), чтобы работали revocation и introspection.
`RefreshTokenStoreInterface` требует `consumeByHash(string $tokenHash): ?RefreshToken`: кастомная
реализация обязана атомарно (CAS/транзакция/Lua) отзывать токен и возвращать его только один раз,
иначе конкурентные refresh-запросы могут получить двух валидных потомков; встроенные
in-memory/Redis (Lua) и SQL (compare-and-swap) реализации это гарантируют.

## OAuth2 client

```php
<?php

declare(strict_types=1);

use Renesans\Http\Client\HttpClient;
use Renesans\OAuth2\Client\InMemoryAuthorizationStateStore;
use Renesans\OAuth2\Client\InMemoryTokenStore;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2ClientOptions;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\Http\Message\Request;

$httpClient = new HttpClient();
$options = new OAuth2ClientOptions(
    clientId: 'web-app',
    clientSecret: 'app-secret',
    redirectUri: 'https://app.example.com/callback',
    authorizationEndpoint: 'https://auth.example.com/authorize',
    tokenEndpoint: 'https://auth.example.com/token',
    revocationEndpoint: 'https://auth.example.com/revoke',
    introspectionEndpoint: 'https://auth.example.com/introspect',
    scopes: ['openid', 'profile'],
    tokenEndpointAuthMethod: 'client_secret_basic',
    leeway: 30,
);

$client = new OAuth2Client(
    $options,
    $httpClient,
    new InMemoryAuthorizationStateStore(ttl: 600),
    new InMemoryTokenStore(),
);

$authRequest = $client->createAuthorizationUrl();
$token = $client->exchangeAuthorizationCode($_GET['code'] ?? '', $_GET['state'] ?? '');
$refreshed = $client->refreshToken($token);
$serviceToken = $client->clientCredentials(['api:read']);

$client->revokeToken($token, 'access_token');
$info = $client->introspectToken($token->accessToken);

$response = $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/me'));
```

`createAuthorizationUrl()` (или `buildAuthorizationUrl()` из README) генерирует PKCE verifier,
`code_challenge`, state и сохраняет их для одноразового `consume()`. `sendAuthorizedRequest()`
подставляет Bearer-токен, обновляет истёкший токен с учётом `leeway` и при `401` делает одно
обновление и один повтор запроса. Для production доступны `RedisAuthorizationStateStore` и
`RedisTokenStore`, а также SQL-реализации. Endpoint'ы клиента требуют HTTPS (`http://` только
loopback с явным `allowInsecureHttp: true`), PSR-18 клиент должен быть non-redirecting и
address-filtering (иначе dev opt-in `allowUnsafeRedirectingClient: true`), ответы `3xx` запрещены;
`RedisTokenStore` по умолчанию хранит refresh-токен с TTL 30 дней, Redis state/token stores
поддерживают `encryptionKey` (fail-closed без ключа или явный `allowPlaintext: true`).

## OIDC relying party

```php
<?php

declare(strict_types=1);

use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\OidcOptions;

$options = new OidcOptions(
    issuer: 'https://auth.example.com',
    clientId: 'web-app',
    clientSecret: 'app-secret',
    redirectUri: 'https://app.example.com/callback',
    scopes: ['openid', 'profile', 'email'],
    postLogoutRedirectUri: 'https://app.example.com/logout',
);

$client = new OidcClient($options, $httpClient);

$auth = $client->createAuthorizationUrl();
$url = $auth->url;

$result = $client->exchangeAuthorizationCode($_GET['code'] ?? '', $_GET['state'] ?? '');
$claims = $result->claims;
$token = $result->token;

$userinfo = $client->fetchUserInfo($token);
$refreshed = $client->refreshToken($token);
$logoutUrl = $client->buildEndSessionUrl($result->idToken(), null, 'logout-state');
```

`OidcClient` самостоятельно выполняет discovery (`${issuer}/.well-known/openid-configuration`) с
кешем, генерирует `state`/`nonce`/PKCE, проверяет ID Token по JWKS (подпись, `iss`, `aud`/`azp`,
`exp`/`iat`/`nbf`, `nonce`, `at_hash`/`c_hash`, `max_age`), загружает UserInfo (требует `sub` и
его совпадение с `sub` ID Token/ожидаемым subject; отсутствие/несовпадение — `UserInfoException`
вместо молчаливого принятия ответа) и строит end-session
URL. При неизвестном `kid` выполняется одно принудительное обновление JWKS, после чего повторные
force-refresh ограничиваются cooldown-интервалом `refreshCooldownSeconds` (по умолчанию 30 с):
в пределах окна возвращается закешированный набор, а токен с неизвестным `kid` отклоняется
(защита от kid-storm); cooldown хранится в `InMemoryJwksCache`/`RedisJwksCache` (в Redis —
атомарно через Lua, общий для процессов), неудачное обновление тоже учитывается, сброс кеша
(`clearJwksCache()`) сбрасывает и cooldown, `refreshCooldownSeconds: 0` отключает ограничение.
Redis-кеши: `RedisOidcAuthorizationStateStore`, `RedisDiscoveryCache`, `RedisJwksCache`;
SQL-адаптер — `renesans/auth-storage-oidc` (`DatabaseOidcAuthorizationStateStore`,
`DatabaseDiscoveryCache`, `DatabaseJwksCache`).

**HTTPS-only endpoints:** `issuer` и все endpoint-ы (`authorization`, `token`, `jwks_uri`,
`userinfo`, `revocation`, `end_session`, `introspection`, PAR, device) должны использовать
`https://`, без userinfo/fragment. `http://` разрешён только для loopback (`localhost`/`127.0.0.1`/
`::1`) и только при явной опции `allowInsecureHttp: true` (dev/тесты). Хосты endpoint-ов должны
совпадать с хостом `issuer` либо входить в явный allowlist `allowedEndpointHosts`
(`OidcOptions`, `ProviderMetadata::fromArray()`, `OidcProviderOptions`, `DiscoveryClient`);
несовпадение — ошибка discovery/конфигурации.

**SSRF/redirect-политика:** `renesans/oidc` требует `renesans/http-client` (и
`renesans/network-policy`). `OidcClient`, `DiscoveryClient`, `TokenClient` и `JwksFetcher`
оборачивают `Renesans\Http\Client\HttpClient` в собственную копию с
`followRedirects=false`/`maxRedirects=0` и `addressFilter` (`EndpointAddressPolicy` на общем
`Renesans\NetworkPolicy\IpAddressPolicy`), разрешающим только global unicast (loopback — только
при `allowInsecureHttp: true`). Произвольный PSR-18 клиент отклоняется с
`InvalidArgumentException`, если он не реализует одновременно
`Renesans\Oidc\Client\NonRedirectingHttpClientInterface` и
`Renesans\Oidc\Client\AddressFilteringHttpClientInterface`: в него через `withAddressFilter()`
передаётся фильтр `EndpointAddressPolicy`, а возвращённый клиент также обязан оставаться
non-redirecting; одного маркера `NonRedirectingHttpClientInterface` недостаточно. Явный dev
opt-in — `allowUnsafeRedirectingClient: true` (только для разработки/тестов). Любые ответы `3xx`
от discovery, token, JWKS и UserInfo endpoint-ов отклоняются без перехода по `Location` и без
повторной отправки `client_secret`/`code`/токенов. Повторная обёртка уже обёрнутого транспорта
не ослабляет политику: `allowInsecureHttp` может только ужесточаться (`true` → `false`), для чего
создаётся транспорт со строгим фильтром адресов.

**Кэш и перевалидация metadata:** `DiscoveryClient` перепроверяет cached/injected
`ProviderMetadata` под запрошенный `issuer` и текущие опции (`allowedEndpointHosts`,
`allowInsecureHttp`); несовпадение инвалидирует запись кеша (`delete()`) и запускает свежий
discovery. `InMemoryDiscoveryCache`/`RedisDiscoveryCache` реализуют
`PolicyAwareDiscoveryCacheInterface::getForPolicy($issuer, $allowedEndpointHosts, $allowInsecureHttp, ?$now)`;
`DiscoveryClient` передаёт им текущие опции. Сохранённые в записи `allowed_endpoint_hosts`/
`allow_insecure_http` не считаются доверенными: несовпадающая/отравленная запись удаляется и
возвращается `null`. Прямой `get()` по умолчанию валидирует запись под безопасную политику
(endpoints только на хосте issuer, без `http://`); при прямом использовании кеша с
`allowedEndpointHosts`/`allowInsecureHttp` вызывайте `getForPolicy()` с актуальной политикой, а
не полагайтесь на `get()`.

## OIDC provider

```php
<?php

declare(strict_types=1);

use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\Oidc\Provider\InMemoryUserInfoProvider;
use Renesans\Oidc\Provider\OidcProvider;
use Renesans\Oidc\Provider\OidcProviderOptions;

$providerOptions = OidcProviderOptions::fromKey(
    issuer: 'https://auth.example.com',
    key: $rsaKey,
    userInfoProvider: new InMemoryUserInfoProvider([
        'user-1' => ['name' => 'Alice', 'email' => 'alice@example.com'],
    ]),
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

$discoveryHandler = $provider->discoveryHandler();
$jwksHandler = $provider->jwksHandler();
$userInfoHandler = $provider->userInfoHandler($accessTokens, $oauth2Options);
```

Провайдер отдаёт `/.well-known/openid-configuration`, `/.well-known/jwks.json` (с `ETag`/`304`),
`/userinfo` (Bearer или form `access_token` для POST, требует scope `openid`) и выпускает ID Token
через хук `IdTokenProviderInterface` в `OAuth2Server` для `authorization_code` и `refresh_token`
(если в scope есть `openid`). Поддерживаются RS*/ES*/EdDSA.

## Advanced flows: device grant, PAR, DPoP, JAR/JARM

OAuth2 server поддерживает расширенные RFC помимо базовых grants; опции включаются через
`ServerOptions` и `OAuth2Server`:

- **Device Authorization Grant (RFC 8628)** — опции `deviceCodeTtl`, `devicePollingInterval`,
  `deviceVerificationUri`; grant `urn:ietf:params:oauth:grant-type:device_code` в
  `allowedGrantTypes` клиента. Эндпоинты: `$server->deviceAuthorizationEndpoint()`,
  `$server->deviceVerificationEndpoint($rateLimiter)`; `DeviceAuthorizationService` создаёт
  device/user-коды, подтверждает/отклоняет их, `TokenEndpoint` отвечает
  `authorization_pending`/`slow_down`/`access_denied`/`expired_token` и выдаёт токены после
  approval. Хранилище — `InMemoryDeviceCodeStore` или `RedisDeviceCodeStore`.
- **Pushed Authorization Requests (RFC 9126)** — `$server->pushedAuthorizationEndpoint()`
  (`POST` с аутентификацией клиента, возвращает `201` с `request_uri` и `expires_in`),
  `AuthorizationEndpoint` принимает только `client_id` + `request_uri` и одноразово потребляет
  запись; `requirePushedAuthorizationRequests: true` в `ServerOptions`/`Client` запрещает обычные
  authorization requests. TTL — `pushedAuthorizationRequestTtl` (по умолчанию 90 секунд),
  хранилища — `InMemoryPushedAuthorizationRequestStore`/`RedisPushedAuthorizationRequestStore`.
- **DPoP (RFC 9449)** — `DpopKeyThumbprint` (RFC 7638 `jkt`), `DpopProof::verify()` (асимметричные
  `ES*`/`RS*`/`EdDSA`, `typ=dpop+jwt`, проверка `htm`/`htu`/`iat`/`jti`/`nonce`/`ath`),
  `DpopProofVerifier` с replay-защитой (`InMemoryDpopReplayStore`/`RedisDpopReplayStore`). При
  заголовке `DPoP` `TokenEndpoint` выдаёт `token_type: "DPoP"`, сохраняет `dpopJkt` и добавляет
  `cnf.jkt` в JWT; `$server->dpopMiddleware(['read'])` требует `Authorization: DPoP` + proof, а
  `BearerTokenMiddleware` отклоняет DPoP-bound токены.
- **JAR / JARM (RFC 9101 / RFC 9205)** — `RequestObjectValidator` проверяет подписанный `request`
  JWT по ключам `Client::$jwks` (`iss`/`client_id`/`aud`/`exp`/`iat`/`nbf`, одноразовость `jti`,
  запрет вложенных `request`/`request_uri`), `AuthorizationEndpoint` принимает `request` и
  `response_mode` `query`/`fragment`/`form_post` и JWT-варианты `*.jwt`/`jwt` через
  `JarmResponder`; подпись ответов задаётся `authorizationResponseJwtManager`,
  `authorizationResponseSigningAlgorithm` и `authorizationResponseTtl`.

```php
<?php

declare(strict_types=1);

use Renesans\Jwt\JwtManager;
use Renesans\OAuth2\Server\ServerOptions;

$options = new ServerOptions(
    issuer: 'https://auth.example.com',
    clock: $clock,
    deviceCodeTtl: 600,
    devicePollingInterval: 5,
    deviceVerificationUri: 'https://auth.example.com/device',
    pushedAuthorizationRequestTtl: 90,
    requirePushedAuthorizationRequests: true,
    dpopProofLifetime: 300,
    authorizationResponseJwtManager: $jarmJwtManager,
    authorizationResponseSigningAlgorithm: 'RS256',
);
$server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $options);
$deviceEndpoint = $server->deviceAuthorizationEndpoint();
$verificationEndpoint = $server->deviceVerificationEndpoint();
$pushedEndpoint = $server->pushedAuthorizationEndpoint();
$dpopMiddleware = $server->dpopMiddleware(['read']);
```

`ServerMetadata`/`$server->metadata()` отражают `device_authorization_endpoint`,
`device_verification_endpoint`, `pushed_authorization_request_endpoint`,
`require_pushed_authorization_requests`, `grant_types_supported`, `response_modes_supported`,
`request_parameter_supported`, `request_uri_parameter_supported`,
`authorization_signing_alg_values_supported` и `dpop_signing_alg_values_supported`. Для
распределённого развёртывания используйте Redis/SQL-хранилища device/PAR/DPoP replay, а
`packages/oauth2-server/tests` покрывает `DeviceAuthorizationFlowTest`,
`PushedAuthorizationFlowTest`, `DpopFlowTest`, `JarJarmFlowTest`, `FuzzSecurityTest` и
`RedisAdvancedStoreTest`.

## Хранилища

`AuthSchema` из `renesans/auth-storage` создаёт таблицы для OAuth2 server/client, OIDC state/кешей
и остальных auth-сущностей: `oauth2_clients`, `oauth2_authorization_codes`, `oauth2_access_tokens`,
`oauth2_refresh_tokens`, `oauth2_client_states`, `oauth2_client_tokens`, `oidc_client_states`,
`oidc_discovery_cache`, `oidc_jwks_cache` и др. SQL-реализации атомарны: `consume` кодов/состояний
выполняется условным удалением/обновлением в транзакции, отзыв семейства — по `family_id`.
SQL-адаптеры разнесены по пакетам `renesans/auth-storage-oauth2-server`,
`renesans/auth-storage-oauth2-client`, `renesans/auth-storage-oidc` с BC-алиасами старых FQCN
`Renesans\AuthStorage\Database*`. `DatabaseRefreshTokenStore` реализует атомарный
`consumeByHash()` через compare-and-swap; `DatabaseTokenStore` (OAuth2 client) принимает
обязательные callbacks `encrypt(string $plaintext, string $aad): string` и
`decrypt(string $ciphertext, string $aad): string` (например, `Encrypter::encrypt/decrypt` с
ключом вне БД): без них конструктор бросает `InvalidArgumentException`, а plaintext допустим
только при явном `allowPlaintext: true` для legacy/тестов. Весь JSON токена (`access_token`,
`refresh_token`, `raw_response`) шифруется AEAD с AAD по `token_key` и хранится в формате
`{"version":2,"ciphertext":"v1:<kid>:<nonce>:<ciphertext>:<tag>"}`. `get()` читает legacy-открытый
JSON (v1) при настроенных callbacks, а следующий `save()` перезаписывает запись в v2 (перестановка
строки, неверный ключ или отсутствие `decrypt` дают `OAuth2ClientException` fail-closed).

См. также [`packages/oidc/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/oidc/README.md),
[`packages/oauth2-server/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/oauth2-server/README.md),
[`packages/oauth2-client/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/oauth2-client/README.md).
