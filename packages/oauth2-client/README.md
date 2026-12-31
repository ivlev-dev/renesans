# Renesans OAuth2 Client

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

PSR-18 OAuth2-клиент: Authorization Code + PKCE, refresh token rotation, client credentials,
revocation, introspection, хранилища токенов и state, автоматическая подстановка Bearer-токена.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/oauth2-client":"0.1.0"}}}'
composer require renesans/oauth2-client:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Зависимости: `php ^8.6`, `psr/http-client ^1.0`, `psr/http-message ^2.0`, `renesans/http-message ^0.1.0`, `renesans/encryption ^0.1.0`; `renesans/redis` опционален (`suggest`) и нужен только для Redis-хранилищ.

## Быстрый старт: Authorization Code + PKCE

```php
use Renesans\Http\Client\HttpClient;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2ClientOptions;
use Renesans\OAuth2\Client\InMemoryTokenStore;

$options = new OAuth2ClientOptions(
    clientId: 'client-id',
    clientSecret: null,
    redirectUri: 'https://app.example.com/oauth/callback',
    authorizationEndpoint: 'https://idp.example.com/oauth/authorize',
    tokenEndpoint: 'https://idp.example.com/oauth/token',
    scopes: ['openid', 'profile', 'email'],
);

$client = new OAuth2Client(
    $options,
    new HttpClient(),
    stateStore: null,
    tokenStore: new InMemoryTokenStore(),
);

$auth = $client->createAuthorizationUrl();
header('Location: ' . $auth->url);
$_SESSION['oauth_state'] = $auth->state;
```

Обработка callback:

```php
$state = $_GET['state'] ?? '';
$code = $_GET['code'] ?? '';

$token = $client->exchangeAuthorizationCode($code, $state);
$accessToken = $token->accessToken;
```

State одноразовый: повторное использование или истёкший state приводят к `InvalidStateException`. State потребляется только после успешного обмена токена; при транзиентной ошибке сети/сервера его можно повторить. PKCE verifier и redirect URI берутся из сохранённого состояния автоматически. Конкурентный refresh защищён single-flight блокировкой (`RefreshLockInterface`, по умолчанию `InProcessRefreshLock`; для кластера передайте Redis-реализацию) и перечитыванием ротированного токена из TokenStore без повторного запроса к серверу.

## Refresh и Client Credentials

```php
$newToken = $client->refreshToken($token);

$serviceToken = $client->clientCredentials(['api:read']);
```

При refresh новый `refresh_token` сохраняется; если сервер его не вернул, используется прежний.
`refreshToken()` принимает `OAuth2Token` или строку с refresh-токеном. Строковый аргумент всегда используется как явный refresh-токен (fallback на TokenStore только для объекта/пустого значения не выполняется).

Отзыв и интроспекция:

```php
$client->revokeToken($token, 'access_token');
$info = $client->introspectToken($token->accessToken, 'access_token');
```

## Authorized requests

```php
use Renesans\Http\Message\Request;

$response = $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/me'));
```

Клиент берёт токен из аргумента или `TokenStore`, при истечении обновляет его (с учётом `leeway`),
подставляет `Authorization: Bearer <token>` (заменяя существующий заголовок). При ответе `401`,
если есть refresh-токен, выполняется одно обновление и один повтор запроса; повторный `401`
возвращается вызывающему коду без зацикливания.

## Token и State stores

```php
use Renesans\OAuth2\Client\InMemoryAuthorizationStateStore;
use Renesans\OAuth2\Client\InMemoryTokenStore;

$stateStore = new InMemoryAuthorizationStateStore(ttl: 600);
$tokenStore = new InMemoryTokenStore();

$client = new OAuth2Client($options, $httpClient, $stateStore, $tokenStore);
$tokenStore->get('default');
$tokenStore->save($token, 'user:42');
$tokenStore->clear('user:42');
```

* `AuthorizationStateStoreInterface`: `save(AuthorizationState $state)`, `consume(string $state, ?int $now = null): ?AuthorizationState`, `cleanup(?int $now = null): int`.
  `consume()` удаляет запись (one-time), истёкшие записи не возвращаются.
* `TokenStoreInterface`: `get(string $key = 'default'): ?OAuth2Token`, `save(OAuth2Token $token, string $key = 'default'): void`, `clear(string $key = 'default'): void`.
  `InMemoryTokenStore` возвращает и истёкший токен — это нужно для refresh.

## Redis-хранилища

Для production доступны `RedisAuthorizationStateStore` и `RedisTokenStore` на базе `renesans/redis`.
Оба принимают `RedisClient`, префикс ключей и опциональные часы; операции выполняются внутри корутин.

```php
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\RedisAuthorizationStateStore;
use Renesans\OAuth2\Client\RedisTokenStore;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;

$redis = new RedisClient(new RedisOptions(
    host: 'redis',
    port: 6379,
    database: 15,
));

$stateStore = new RedisAuthorizationStateStore(
    $redis,
    prefix: 'app:oauth2:state:',
    encryptionKey: 'replace-with-secret-from-secrets-manager',
    clock: static fn (): int => time(),
    ttl: 600,
);

$tokenStore = new RedisTokenStore(
    $redis,
    prefix: 'app:oauth2:token:',
    encryptionKey: 'replace-with-secret-from-secrets-manager',
    clock: static fn (): int => time(),
);

$client = new OAuth2Client($options, $httpClient, $stateStore, $tokenStore);
```

* `RedisAuthorizationStateStore implements AuthorizationStateStoreInterface`:
  `save(AuthorizationState $state)`, `consume(string $state, ?int $now = null): ?AuthorizationState`,
  `cleanup(?int $now = null): int`. Состояние сериализуется в JSON (verifier, redirect URI, scopes, nonce,
  createdAt/expiresAt), TTL ограничен `min(expiresAt, createdAt + ttl)`. `consume()` атомарно читает и удаляет
  ключ через Lua `GET`+`DEL`, поэтому state одноразовый даже при параллельных запросах; истёкший, повторный
  или повреждённый state возвращает `null`. `cleanup()` удаляет истёкшие и повреждённые записи своего префикса.
* `RedisTokenStore implements TokenStoreInterface`: `get()`, `save()`, `clear()`, `has()` с ключом по умолчанию
  `default` и произвольными ключами. Токен сериализуется в JSON вместе с `rawResponse`. Если у токена есть
  `refreshToken`, запись хранится с ограниченным TTL `refreshTokenTtl` (по умолчанию 2592000 секунд);
  иначе TTL вычисляется по `expiresAt` (токен без `refreshToken` и без срока живёт без TTL, уже истёкший не сохраняется).
  Конструкторы `RedisTokenStore`, `RedisAuthorizationStateStore` и `RedisOidcAuthorizationStateStore` fail-closed: требуется `encryptionKey` (ключ хранится вне Redis), чувствительные JSON-поля шифруются AEAD XChaCha20Poly1305 через `renesans/encryption` (`Encrypter`, префикс `enc:`), а подмена открытого JSON при включённом шифровании отклоняется. Для обратной совместимости/dev допускается явный небезопасный opt-in `allowPlaintext: true` — без него создание хранилища без ключа бросает `InvalidArgumentException`.
* Префиксы по умолчанию: `renesans:oauth2:state:` и `renesans:oauth2:token:`; пустой префикс запрещён.

## Опции (OAuth2ClientOptions)

```php
$options = new OAuth2ClientOptions(
    clientId: 'client-id',
    clientSecret: 'client-secret',
    redirectUri: 'https://app.example.com/callback',
    authorizationEndpoint: 'https://idp.example.com/authorize',
    tokenEndpoint: 'https://idp.example.com/token',
    revocationEndpoint: 'https://idp.example.com/revoke',
    introspectionEndpoint: 'https://idp.example.com/introspect',
    scopes: ['openid'],
    tokenEndpointAuthMethod: 'client_secret_basic',
    defaultHeaders: ['X-Tenant' => 'main'],
    leeway: 30,
    clock: static fn (): int => time(),
);
```

* `clientSecret: null` — публичный клиент, метод по умолчанию `none`.
* `tokenEndpointAuthMethod`: `client_secret_basic` (RFC 6749 url-encoded Basic), `client_secret_post`, `none`.
* Методы-копии: `withScopes()`, `withRedirectUri()`, `withLeeway()`, `withTokenEndpointAuthMethod()`.
* Некорректные URL, пустой `clientId`, отсутствие секрета для confidential-метода, отрицательный `leeway` приводят к `InvalidConfigurationException`.
* По умолчанию endpoint'ы обязаны использовать HTTPS; `http://` разрешён только для loopback и только с `allowInsecureHttp: true`. HTTP-клиент должен быть non-redirecting и поддерживать address filter (`Renesans\Http\Client\HttpClient` либо интерфейсы `NonRedirectingHttpClientInterface` + `AddressFilteringHttpClientInterface`); иначе требуется явный unsafe opt-in `allowUnsafeRedirectingClient: true` (только для разработки). Любые ответы 3xx отклоняются.

## Модели

* `OAuth2Token`: `accessToken`, `tokenType`, `refreshToken`, `expiresAt`, `scopes`, `rawResponse`;
  `getExpiresIn(?int $now = null)`, `isExpired(?int $now = null, int $leeway = 0)`, `hasRefreshToken()`,
  `withAccessToken()`, `withRefreshToken()`, `withScopes()`, `withTokens()`, `toArray()`, `fromResponse()`.
* `AuthorizationRequest`: `url`, `state`, `codeVerifier`, `codeChallenge`, `codeChallengeMethod`, `scopes`, `redirectUri`, `nonce`;
  статический `buildAuthorizationUrl(OAuth2ClientOptions $options, ...)`.
* `AuthorizationState`: `state`, `codeVerifier`, `redirectUri`, `scopes`, `nonce`, `createdAt`, `expiresAt`, `isExpired()`.
* `Pkce`: `generateVerifier(int $bytes = 32)`, `challengeS256(string $verifier)`, `challengePlain(string $verifier)`,
  `base64UrlEncode()`, `base64UrlDecode()`.

## Исключения

Namespace `Renesans\OAuth2\Client\Exception`, все наследуют `OAuth2ClientException` (`RuntimeException`):

* `InvalidStateException` — неизвестный, истёкший или повторно использованный state.
* `TokenRequestException` — OAuth2 error response (`error`, `errorDescription`, `statusCode`) и некорректный ответ токен-эндпоинта.
* `OAuth2ServerErrorException` — HTTP 5xx и не-OAuth2 ошибки сервера (со статусом и фрагментом тела).
* `MissingRefreshTokenException` — нет refresh-токена для обновления.
* `InvalidConfigurationException` — неверные опции или отсутствующий endpoint.

Секреты клиента не попадают в тексты исключений.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/oauth2-client/tests
docker compose exec -T php ./vendor/bin/phpunit --testsuite OAuth2Client
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/oauth2-client
```

Тесты Redis-хранилищ (`RedisStoresTest`) используют реальный сервис `redis` (по умолчанию `REDIS_HOST=redis`,
`REDIS_PORT=6379`, `REDIS_DB=15`), уникальный префикс на тест и очищают свои ключи после выполнения.

## Device Authorization Grant (RFC 8628)

Опция `OAuth2ClientOptions::$deviceAuthorizationEndpoint` включает helper-методы:

```php
$options = new OAuth2ClientOptions(
    clientId: 'device-client',
    clientSecret: 'secret',
    redirectUri: null,
    authorizationEndpoint: 'https://idp.example.com/authorize',
    tokenEndpoint: 'https://idp.example.com/token',
    deviceAuthorizationEndpoint: 'https://idp.example.com/device',
);

$client = new OAuth2Client($options, $httpClient, tokenStore: new InMemoryTokenStore());
$authorization = $client->startDeviceAuthorization(['openid', 'read']);
echo 'Откройте ' . $authorization->verificationUri . ' и введите ' . $authorization->userCode;

try {
    $token = $client->waitForDeviceToken($authorization);
} catch (\Renesans\OAuth2\Client\Exception\DeviceAuthorizationPendingException $e) {
}
```

- `DeviceAuthorization` — `deviceCode`, `userCode`, `verificationUri`, `verificationUriComplete`, `expiresIn`, `interval`, `expiresAt`, `rawResponse`, `isExpired()`, `getExpiresIn()`, `fromResponse()`.
- `startDeviceAuthorization(?array $scopes = null): DeviceAuthorization` — `POST` на device endpoint с client auth и `scope`.
- `pollDeviceToken(DeviceAuthorization|string $deviceCode): OAuth2Token` — один опрос token endpoint с `grant_type=urn:ietf:params:oauth:grant-type:device_code`; при успехе сохраняет токен в `TokenStore`; ошибки преобразуются в `DeviceAuthorizationPendingException` (`authorization_pending`), `SlowDownException` (`slow_down`), `ExpiredTokenException` (`expired_token`), `AccessDeniedException` (`access_denied`), все наследуют `TokenRequestException`.
- `waitForDeviceToken(DeviceAuthorization $authorization, ?callable $sleeper = null, ?int $maxAttempts = null): OAuth2Token` — цикл опроса с учётом `interval` и увеличения интервала при `slow_down`.

## Pushed Authorization Requests (RFC 9126)

Опция `pushedAuthorizationEndpoint`:

```php
$options = new OAuth2ClientOptions(
    clientId: 'web-app',
    clientSecret: 'secret',
    redirectUri: 'https://app.example.com/callback',
    authorizationEndpoint: 'https://idp.example.com/authorize',
    tokenEndpoint: 'https://idp.example.com/token',
    pushedAuthorizationEndpoint: 'https://idp.example.com/par',
);

$client = new OAuth2Client($options, $httpClient);
$pushed = $client->createPushedAuthorizationRequest(scopes: ['openid'], state: 'state-1', nonce: 'nonce-1');
header('Location: ' . $pushed->authorizationUrl);
```

- `PushedAuthorizationRequest` — `requestUri`, `expiresIn`, `expiresAt`, `authorizationUrl`, `rawResponse`, `isExpired()`, `fromResponse()`.
- `pushAuthorizationRequest(array $authorizationParams): PushedAuthorizationRequest` — низкоуровневый `POST` form на PAR endpoint (при `client_secret_basic` параметр `client_id` из тела убирается, чтобы не смешивать методы аутентификации).
- `createPushedAuthorizationRequest(?array $scopes = null, ?string $state = null, ?string $nonce = null, bool $usePkce = true, ?array $extraParams = []): PushedAuthorizationRequest` — строит authorization-параметры (PKCE/state/nonce/dpop_jkt), сохраняет state, отправляет их в PAR и возвращает `authorizationUrl` вида `authorize?client_id=...&request_uri=...`.

## DPoP (RFC 9449)

`OAuth2ClientOptions::$dpopKey` принимает асимметричный ключ `Renesans\Jwt\Key\KeyInterface` (EC/RSA/EdDSA). Поддерживаются `ES256/ES384/ES512/RS256/RS384/RS512/EdDSA`; HMAC и приватные параметры в JWK не используются.

- `DpopProofBuilder` — `build(string $method, string $url, ?string $accessToken = null, ?string $nonce = null, ?int $now = null, ?string $jti = null): string`, `thumbprint()` (RFC 7638), `jwk()`, `normalizeHtu()`. Заголовок proof: `typ=dpop+jwt`, `alg`, публичный `jwk`; claims: `jti`, `htm`, `htu` (без query/fragment), `iat`, опционально `ath` (для resource request) и `nonce`.
- С `dpopKey` клиент автоматически:
  - добавляет `dpop_jkt` в authorization URL/PAR-параметры;
  - прикрепляет заголовок `DPoP` ко всем token/PAR/revocation/introspection запросам;
  - для токена с `token_type=DPoP` в `sendAuthorizedRequest()` отправляет `Authorization: DPoP <token>` и proof с `ath` по целевому URL/методу; без ключа — `InvalidConfigurationException`.
- `OAuth2Token::$tokenType` сохраняет `DPoP` из ответа token endpoint. `refreshToken()` и `sendAuthorizedRequest()` учитывают DPoP-привязку.

```php
use Renesans\Jwt\Key\EcKey;

$options = new OAuth2ClientOptions(
    clientId: 'client-id',
    clientSecret: null,
    redirectUri: 'https://app.example.com/callback',
    authorizationEndpoint: 'https://idp.example.com/authorize',
    tokenEndpoint: 'https://idp.example.com/token',
    dpopKey: $ecKey,
);

$client = new OAuth2Client($options, $httpClient);
$token = $client->exchangeAuthorizationCode($code, $state);
$response = $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/me'));
```

## JARM response (RFC 9205)

- `JarmResponse::verify(string $jwt, KeySet $keys, string $issuer, string $clientId, int $now, int $leeway = 30): JarmResponse` проверяет подпись через `JwtManager` (только асимметричные алгоритмы, запрет HMAC/none), `typ=oauth-authz-resp+jwt`, `iss`, `aud` (содержит `client_id`), `exp`/`iat`/`nbf` с leeway, наличие ровно одного из `code`/`error` (одновременное запрещено), корректность `error_description`/`state`; возвращает `claims`, `code`, `state`, `error`, `errorDescription`.
- `JarmResponse::extractResponseParameter(array $parameters): string` извлекает JWT из `response` (query/fragment/form_post).
- `OAuth2Client::parseJarmResponse(string $jwt, KeySet $keys, string $issuer): JarmResponse` — обёртка с часами/leeway/`clientId` из опций.

```php
$response = $client->parseJarmResponse(
    JarmResponse::extractResponseParameter(['response' => $jwt]),
    $providerKeys,
    'https://idp.example.com',
);
if ($response->error !== null) {
    throw new OAuth2ClientException($response->error);
}
$token = $client->exchangeAuthorizationCode((string) $response->code, (string) $response->state);
```

## Дополнительные тесты

`OAuth2ClientAdvancedFlowsTest` покрывает Device/PAR/DPoP/JARM helpers и end-to-end привязку proof к запросам, `FuzzClientTest` — детерминированный fuzz base64url/PKCE, разбора token response, JWT/JARM, DPoP URL и опций.
