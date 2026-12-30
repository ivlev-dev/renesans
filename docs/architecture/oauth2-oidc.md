# Архитектура OAuth2 и OpenID Connect

Пакеты: [`renesans/oauth2-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/oauth2-server/README.md),
[`renesans/oauth2-client`](https://github.com/ivlev-dev/renesans/blob/main/packages/oauth2-client/README.md),
[`renesans/oidc`](https://github.com/ivlev-dev/renesans/blob/main/packages/oidc/README.md),
[`renesans/jwt`](https://github.com/ivlev-dev/renesans/blob/main/packages/jwt/README.md),
[`renesans/auth-storage`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage/README.md).

## Authorization Code + PKCE

```mermaid
sequenceDiagram
    participant User
    participant Client as OAuth2 Client / OIDC RP
    participant AuthEP as AuthorizationEndpoint
    participant Consent as Consent handler
    participant TokenEP as TokenEndpoint
    participant CodeStore as AuthorizationCodeStore
    participant AccessStore as AccessTokenStore
    participant RefreshStore as RefreshTokenStore
    participant API as Resource Server

    User->>Client: GET /protected
    Client->>Client: generate state, code_verifier, code_challenge S256
    Client->>Client: save AuthorizationState
    Client-->>User: redirect to /authorize
    User->>AuthEP: GET /authorize client_id redirect_uri scope state challenge
    AuthEP->>AuthEP: validate client, redirect_uri, scope, PKCE
    AuthEP->>Consent: decide(user, scopes)
    Consent-->>AuthEP: approve userId scopes authTime
    AuthEP->>CodeStore: save hash(code), userId, challenge, nonce, expiresAt
    AuthEP-->>User: 302 redirect_uri?code=...&state=...
    User->>Client: GET /callback?code&state
    Client->>Client: consume state, load code_verifier
    Client->>TokenEP: POST /token grant_type=authorization_code code verifier client auth
    TokenEP->>CodeStore: consume(hash(code))
    CodeStore-->>TokenEP: AuthorizationCode or null
    TokenEP->>TokenEP: verify PKCE, redirect_uri, expiry, client
    TokenEP->>AccessStore: save hash(access_token) or jwt jti
    TokenEP->>RefreshStore: save hash(refresh_token), familyId
    TokenEP-->>Client: access_token token_type expires_in refresh_token id_token?
    Client->>API: request with Authorization Bearer access_token
    API->>AccessStore: find token and validate scopes
    AccessStore-->>API: AccessToken
    API-->>Client: 200 resource
```

Ключевые свойства:

- `AuthorizationEndpoint` не редиректит на незарегистрированный/неточный `redirect_uri`
  (возвращает JSON 400), после валидации ошибки уходят redirect'ом с `error`/`state`;
- для public-клиентов PKCE обязателен; по умолчанию разрешён только `S256`, а `plain` запрещён
  (`allowPlainPkce: false`, включается только явной опцией); `code_challenge_method` требуется
  указывать явно; неудачная проверка verifier не сжигает код;
- коды одноразовые (`consume`), с TTL `authorizationCodeTtl`;
- в хранилище только SHA-256 хеши кодов/токенов и `secretHash` клиентов;
- ответы с токенами/ошибками имеют `Cache-Control: no-store`, `Pragma: no-cache`.

## Refresh Token Rotation и reuse detection

```mermaid
flowchart TD
    Req["POST /token grant_type=refresh_token"] --> Consume["RefreshStore.consumeByHash(tokenHash) — atomic CAS/Lua"]
    Consume -->|not found| Invalid["400 invalid_grant"]
    Consume -->|already revoked| Reuse["Reuse detected"]
    Reuse --> RevokeFamily["revokeFamily(familyId) for refresh and access tokens"]
    RevokeFamily --> Invalid
    Consume -->|active| Check["verify client, expiry, scope subset"]
    Check -->|invalid| Invalid
    Check -->|valid| Rotate["save new refresh with same familyId and parentTokenHash"]
    Rotate --> Issue["issue new access token (opaque or JWT)"]
    Issue --> Resp["200 access_token + rotated refresh_token"]
```

- rotation включена по умолчанию (`enableRefreshRotation: true`); старый токен атомарно
  потребляется `RefreshTokenStoreInterface::consumeByHash()` (in-memory/Redis Lua/SQL CAS),
  поэтому конкурентные запросы не получают двух валидных потомков, а повторное/конкурентное
  использование отзывает всё семейство;
- scope при refresh можно сужать, но не расширять относительно исходного grant/scope клиента;
- отзыв refresh-токена отзывает access-токены того же семейства;
- `RevocationEndpoint` по RFC 7009 всегда отвечает `200` для валидного запроса и не раскрывает
  существование токена; `IntrospectionEndpoint` по RFC 7662 deny-by-default — доступен только
  `client_id` из явного `introspectionClients` allowlist (иначе `403 unauthorized_client`) и
  возвращает `{"active": false}` для неизвестных/истёкших/отозванных токенов.

## JWT access-токены и resource middleware

```mermaid
flowchart LR
    Req["HTTP request"] --> Bearer["BearerTokenMiddleware"]
    Bearer --> Extract["Extract Authorization: Bearer"]
    Extract -->|missing or invalid| E401["401 WWW-Authenticate"]
    Extract -->|token| Resolve["TokenService.resolveAccessToken"]
    Resolve -->|JWT mode| Verify["JwtManager.validate signature + claims"]
    Verify --> Store["AccessTokenStore lookup hash/jti"]
    Resolve -->|opaque| Store
    Store -->|missing expired revoked| E401
    Store -->|active| Scope{"required scopes subset?"}
    Scope -->|no| E403["403 insufficient_scope"]
    Scope -->|yes| Attr["Attach AccessToken + AccessTokenContext"]
    Attr --> Next["handler"]
```

В JWT-режиме (`ServerOptions::jwtManager`) access-токен подписывается через `JwtManager`, а его хеш
и `jti` всё равно сохраняются в `AccessTokenStore`, поэтому работают revocation/introspection и
проверка состояния при каждом запросе. Refresh-токены всегда opaque.

## Advanced flows (device grant, PAR, DPoP, JAR/JARM)

```mermaid
flowchart LR
    Device["Device Authorization / Verification endpoints"] --> DeviceCodes["DeviceCodeStore (InMemory / Redis / SQL)"]
    DeviceCodes --> Token["TokenEndpoint (device_code grant)"]
    PAR["PushedAuthorizationEndpoint"] --> PARStore["PAR store (одноразовый request_uri, TTL 90с)"]
    PARStore --> AuthEP["AuthorizationEndpoint"]
    AuthEP --> JAR["RequestObjectValidator (JAR, jti replay)"]
    AuthEP --> JARM["JarmResponder (query / fragment / form_post / *.jwt)"]
    Token --> DPoP["DpopProofVerifier + DpopReplayStore"]
    DPoP --> Resource["DpopTokenMiddleware (cnf.jkt, ath)"]
```

- **Device Authorization Grant (RFC 8628)** — `DeviceAuthorizationEndpoint`,
  `DeviceVerificationEndpoint`, `DeviceAuthorizationService` и grant
  `urn:ietf:params:oauth:grant-type:device_code`; `TokenEndpoint` отдаёт
  `authorization_pending`/`slow_down`/`access_denied`/`expired_token` и после approval одноразово
  выдаёт токены. Коды хранятся как SHA-256 хеши в `InMemoryDeviceCodeStore` или `RedisDeviceCodeStore`.
- **PAR (RFC 9126)** — `PushedAuthorizationEndpoint` требует аутентификацию клиента и возвращает
  `201 {request_uri, expires_in}`; `AuthorizationEndpoint` принимает только `client_id` +
  `request_uri`, одноразово потребляет запись и проверяет TTL/привязку клиента.
  `requirePushedAuthorizationRequests` запрещает обычные authorization requests.
- **DPoP (RFC 9449)** — `DpopKeyThumbprint` вычисляет RFC 7638 `jkt`, `DpopProof::verify()`
  проверяет подпись встроенного публичного JWK, `typ=dpop+jwt`, `htm`/`htu`/`iat`/`jti`/`nonce`/
  `ath`; `TokenEndpoint` при `DPoP` выпускает `token_type: "DPoP"`, сохраняет `dpopJkt` и `cnf.jkt`,
  `DpopTokenMiddleware` требует `Authorization: DPoP` + proof, а `BearerTokenMiddleware` отклоняет
  DPoP-bound токены. Replay-защита — `InMemoryDpopReplayStore` или `RedisDpopReplayStore`.
- **JAR/JARM (RFC 9101/9205)** — `RequestObjectValidator` проверяет подписанный `request` JWT по
  `Client::$jwks` (issuer/client_id/audience/exp/iat/nbf, одноразовый `jti`, запрет вложенных
  `request`/`request_uri`); `JarmResponder` поддерживает `query`, `fragment`, `form_post` и
  JWT-режимы (`query.jwt`/`fragment.jwt`/`form_post.jwt`/`jwt`), метаданные `ServerMetadata`
  отражают соответствующие endpoints, grant types, response modes и signing algorithms.

Redis-хранилища advanced-flow (`RedisDeviceCodeStore`, `RedisPushedAuthorizationRequestStore`,
`RedisDpopReplayStore`) используют Lua для атомарного `consume()`/replay-проверок; SQL-схема
`AuthSchema` покрывает базовые OAuth2/OIDC-сущности (clients, codes, access/refresh, client/OIDC
state, discovery/JWKS-кеши). Тесты: `DeviceAuthorizationFlowTest`, `PushedAuthorizationFlowTest`,
`DpopFlowTest`, `JarJarmFlowTest`, `FuzzSecurityTest`, `RedisAdvancedStoreTest`.

## OIDC Relying Party

```mermaid
sequenceDiagram
    participant Browser
    participant RP as OidcClient
    participant Discovery as DiscoveryClient + cache
    participant Provider as OIDC Provider
    participant Jwks as JwksFetcher + cache
    participant JWT as JwtManager

    RP->>Discovery: get issuer metadata
    Discovery->>Provider: GET /.well-known/openid-configuration
    Provider-->>Discovery: issuer, endpoints, jwks_uri, alg values
    Discovery-->>RP: cached ProviderMetadata
    RP->>RP: createAuthorizationUrl with state, nonce, PKCE
    RP-->>Browser: redirect to authorization_endpoint
    Browser->>Provider: authorize
    Provider-->>Browser: redirect callback?code&state
    Browser->>RP: callback code + state
    RP->>RP: consume state, read code_verifier and nonce
    RP->>Provider: POST token_endpoint code + code_verifier + client auth
    Provider-->>RP: access_token, refresh_token, id_token
    RP->>Jwks: getKeys(jwks_uri)
    Jwks->>Provider: GET jwks_uri
    Provider-->>Jwks: JWKS
    Jwks-->>RP: KeySet
    RP->>JWT: validate id_token signature, iss, aud, exp, nonce, at_hash, c_hash
    JWT-->>RP: claims
    RP->>Provider: GET userinfo with Bearer access_token
    Provider-->>RP: userinfo claims
    RP-->>Browser: authenticated session
```

- discovery кешируется (`InMemoryDiscoveryCache`/`RedisDiscoveryCache`/`DatabaseDiscoveryCache`);
- JWKS кешируются с TTL; при неизвестном `kid` выполняется одно принудительное обновление с
  cooldown-троттлингом `refreshCooldownSeconds` (по умолчанию 30 с, для multi-process в Redis
  атомарно через Lua) против kid-storm; неудачная попытка тоже учитывается, `clearJwksCache()`
  сбрасывает cooldown;
- запрещены `alg=none` и HMAC-алгоритмы при публичном JWKS, алгоритм должен входить в
  `id_token_signing_alg_values_supported`;
- проверяются `iss` (точное совпадение), `aud` (строка/массив с `client_id`, `azp` при нескольких
  audience), `exp`/`iat`/`nbf` с leeway, `nonce` (кроме refresh), `sub`, `at_hash`/`c_hash`,
  `auth_time` при `max_age`;
- state одноразовый (`consume`) с TTL 600 секунд;
- **HTTPS-only:** `issuer` и все endpoint-ы (`authorization`, `token`, `jwks_uri`, `userinfo`,
  `revocation`, `end_session`, `introspection`, PAR, device) обязаны использовать `https://`, без
  userinfo/fragment; `http://` допускается только для loopback (`localhost`/`127.0.0.1`/`::1`) и
  только при явном `allowInsecureHttp: true` (dev). Хосты endpoint-ов должны совпадать с хостом
  issuer либо входить в явный allowlist `allowedEndpointHosts` (`OidcOptions`, `ProviderMetadata`,
  `OidcProviderOptions`); иначе — ошибка discovery/конфигурации.
- **HTTP-транспорт без редиректов:** `renesans/oidc` требует `renesans/http-client` (и
  `renesans/network-policy`); `OidcClient`/`DiscoveryClient`/`TokenClient`/`JwksFetcher`
  оборачивают `HttpClient` с `followRedirects=false`/`maxRedirects=0` и `addressFilter`
  (`EndpointAddressPolicy` на общем `IpAddressPolicy` — только global unicast, loopback лишь при
  `allowInsecureHttp`), отклоняют произвольный PSR-18 клиент, не реализующий одновременно
  `NonRedirectingHttpClientInterface` и `AddressFilteringHttpClientInterface` (`withAddressFilter()`
  получает фильтр `EndpointAddressPolicy`; marker-only отклоняется без
  `allowUnsafeRedirectingClient: true`), и любые ответы `3xx` без перехода по `Location`/
  повторной отправки секретов или кодов.
- **Перевалидация metadata:** cached/injected `ProviderMetadata` перепроверяется `DiscoveryClient`
  под запрошенный `issuer` и текущие `allowedEndpointHosts`/`allowInsecureHttp`; при несовпадении
  запись кеша удаляется и выполняется свежий discovery. `InMemoryDiscoveryCache`/
  `RedisDiscoveryCache` реализуют `PolicyAwareDiscoveryCacheInterface::getForPolicy()` и
  игнорируют сохранённые в записи поля политики; отравленная запись (расширенный allowlist или
  `http://`) удаляется, а прямой `get()` валидирует под безопасную политику (хост issuer, без
  `http://`).

## OIDC Provider

```mermaid
flowchart TD
    Disc["DiscoveryHandler"] --> Meta["ProviderMetadata JSON"]
    JwksH["JwksHandler"] --> JWKS["Public JWKS + ETag 304"]
    AuthEP["AuthorizationEndpoint"] --> Code["AuthorizationCode with nonce and authTime"]
    TokenEP["TokenEndpoint"] --> Hook["IdTokenProviderInterface"]
    Hook --> Issuer["IdTokenIssuer"]
    Issuer --> IDT["ID Token: iss sub aud iat exp auth_time nonce at_hash"]
    TokenEP --> IDT
    UI["UserInfoHandler"] --> TokenService["TokenService validate access token"]
    TokenService --> Claims["Claims with guaranteed sub"]
    UI --> Claims
    OAuth["OAuth2Server"] --> TokenEP
    OAuth --> AuthEP
```

`OidcProvider` собирается из `OidcProviderOptions` (`issuer`, `idTokenManager`, `signingAlgorithm`,
`userInfoProvider`, `jwksKeys` или `OidcProviderOptions::fromKey`) и подключается к `OAuth2Server`
через `idTokenProvider: $provider->idTokenProvider()`. Поддерживаются RS256/384/512,
ES256/384/512 и EdDSA.

## Хранилища и атомарность

| Сущность | In-memory | Redis | SQL (`auth-storage`) |
|----------|-----------|-------|----------------------|
| OAuth2 clients | `InMemoryClientStore` | `RedisClientStore` | `DatabaseClientStore` (`auth-storage-oauth2-server`) |
| Authorization codes | `InMemoryAuthorizationCodeStore` | `RedisAuthorizationCodeStore` | `DatabaseAuthorizationCodeStore` (`auth-storage-oauth2-server`) |
| Access tokens | `InMemoryAccessTokenStore` | `RedisAccessTokenStore` | `DatabaseAccessTokenStore` (`auth-storage-oauth2-server`) |
| Refresh tokens | `InMemoryRefreshTokenStore` | `RedisRefreshTokenStore` | `DatabaseRefreshTokenStore` (`auth-storage-oauth2-server`) |
| OAuth2 client state/token | `InMemory*Store` | `Redis*Store` | `DatabaseAuthorizationStateStore`, `DatabaseTokenStore` (`auth-storage-oauth2-client`; токены шифруются AEAD v2, callbacks обязательны/fail-closed, legacy v1 читается и перезаписывается в v2) |
| OIDC state/discovery/JWKS | `InMemory*` | `Redis*Cache`, `RedisOidcAuthorizationStateStore` | `DatabaseOidcAuthorizationStateStore`, `DatabaseDiscoveryCache`, `DatabaseJwksCache` (`auth-storage-oidc`) |
| Device codes / PAR / DPoP replay | `InMemoryDeviceCodeStore`, `InMemoryPushedAuthorizationRequestStore`, `InMemoryDpopReplayStore` | `RedisDeviceCodeStore`, `RedisPushedAuthorizationRequestStore`, `RedisDpopReplayStore` | — |

Redis-реализации используют Lua для атомарного `consume()`/`consumeByHash()` и `revokeFamily()`;
SQL-реализации — транзакции и условные `UPDATE`/`DELETE` (CAS), старые имена `Renesans\AuthStorage\Database*`
доступны как BC-алиасы при установленном соответствующем `auth-storage-*` адаптере. TTL в SQL не
удаляет записи сам: вызывайте `purge()`/`cleanup()`/`gc()` по расписанию.

См. также [гайд OAuth2/OIDC](../guides/oauth2-oidc.md).
