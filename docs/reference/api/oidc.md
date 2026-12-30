# Пакет `renesans/oidc`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Oidc\Client`, `Renesans\Oidc\Exception`, `Renesans\Oidc\Provider`, `Renesans\Oidc\Support`. Публичных типов: 51.

## `Renesans\Oidc\Client\AddressFilteringHttpClientInterface`

**interface** · namespace `Renesans\Oidc\Client`

Contract for PSR-18 clients that can enforce connection-time IP address filtering (DNS rebinding / SSRF protection) for OIDC endpoints. Implementations must return a client (possibly a new instance) that refuses to connect to any resolved IP address for which the supplied filter returns false, while preserving non-redirecting behavior. OIDC requires this interface together with NonRedirectingHttpClientInterface; marker-only clients are rejected unless allowUnsafeRedirectingClient is explicitly set.

**Methods**

- `public function withAddressFilter(Closure $addressFilter): Psr\Http\Client\ClientInterface`

## `Renesans\Oidc\Client\DiscoveryCacheInterface`

**interface** · namespace `Renesans\Oidc\Client`

**Methods**

- `public function delete(string $issuer): void`
- `public function get(string $issuer, ?int $now = null): ?Renesans\Oidc\Client\ProviderMetadata`
- `public function set(string $issuer, Renesans\Oidc\Client\ProviderMetadata $metadata, ?int $expiresAt = null): void`

## `Renesans\Oidc\Client\DiscoveryClient`

**class** · namespace `Renesans\Oidc\Client`

**Methods**

- `public function __construct(Psr\Http\Client\ClientInterface $httpClient, ?Renesans\Oidc\Client\DiscoveryCacheInterface $cache = null, ?Closure $clock = null, ?Renesans\Oidc\Client\ProviderMetadata $metadata = null, array $allowedEndpointHosts = [], bool $allowInsecureHttp = false, bool $allowUnsafeRedirectingClient = false)`
- `public function discover(string $issuer, int $ttlSeconds = 3600, bool $refresh = false): Renesans\Oidc\Client\ProviderMetadata`

## `Renesans\Oidc\Client\IdTokenValidator`

**final class** · namespace `Renesans\Oidc\Client`

**Methods**

- `public function __construct(Renesans\Oidc\Client\OidcOptions $options, Renesans\Oidc\Client\JwksProviderInterface $jwks, ?Closure $clock = null)`
- `public function validate(string $idToken, Renesans\Oidc\Client\ProviderMetadata $metadata, ?string $expectedNonce = null, ?string $accessToken = null, ?string $code = null, ?int $maxAge = null): Renesans\Oidc\Client\OidcClaims`

## `Renesans\Oidc\Client\InMemoryDiscoveryCache`

**final class** · namespace `Renesans\Oidc\Client`

- Реализует: `Renesans\Oidc\Client\DiscoveryCacheInterface`, `Renesans\Oidc\Client\PolicyAwareDiscoveryCacheInterface`

**Methods**

- `public function __construct(?Closure $clock = null, int $ttlSeconds = 3600)`
- `public function clear(): void`
- `public function count(?int $now = null): int`
- `public function delete(string $issuer): void`
- `public function get(string $issuer, ?int $now = null): ?Renesans\Oidc\Client\ProviderMetadata`
- `public function getForPolicy(string $issuer, array $allowedEndpointHosts, bool $allowInsecureHttp, ?int $now = null): ?Renesans\Oidc\Client\ProviderMetadata`
- `public function set(string $issuer, Renesans\Oidc\Client\ProviderMetadata $metadata, ?int $expiresAt = null): void`

## `Renesans\Oidc\Client\InMemoryJwksCache`

**final class** · namespace `Renesans\Oidc\Client`

- Реализует: `Renesans\Oidc\Client\JwksCacheInterface`, `Renesans\Oidc\Client\JwksRefreshThrottleInterface`

**Methods**

- `public function __construct(?Closure $clock = null, int $ttlSeconds = 3600)`
- `public function clear(): void`
- `public function delete(string $jwksUri): void`
- `public function get(string $jwksUri, ?int $now = null): ?Renesans\Jwt\Key\KeySet`
- `public function reserveRefresh(string $jwksUri, int $now, int $cooldownSeconds): bool`
- `public function set(string $jwksUri, Renesans\Jwt\Key\KeySet $keys, ?int $expiresAt = null): void`

## `Renesans\Oidc\Client\InMemoryOidcAuthorizationStateStore`

**final class** · namespace `Renesans\Oidc\Client`

- Реализует: `Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface`, `Renesans\Oidc\Client\PeekableOidcAuthorizationStateStoreInterface`

**Methods**

- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\Oidc\Client\OidcAuthorizationState`
- `public function count(?int $now = null): int`
- `public function peek(string $state, ?int $now = null): ?Renesans\Oidc\Client\OidcAuthorizationState`
- `public function save(Renesans\Oidc\Client\OidcAuthorizationState $state): void`

## `Renesans\Oidc\Client\JwksCacheInterface`

**interface** · namespace `Renesans\Oidc\Client`

**Methods**

- `public function clear(): void`
- `public function delete(string $jwksUri): void`
- `public function get(string $jwksUri, ?int $now = null): ?Renesans\Jwt\Key\KeySet`
- `public function set(string $jwksUri, Renesans\Jwt\Key\KeySet $keys, ?int $expiresAt = null): void`

## `Renesans\Oidc\Client\JwksFetcher`

**final class** · namespace `Renesans\Oidc\Client`

- Реализует: `Renesans\Oidc\Client\JwksProviderInterface`

**Methods**

- `public function __construct(Psr\Http\Client\ClientInterface $httpClient, ?Closure $clock = null, int $ttlSeconds = 3600, ?Renesans\Oidc\Client\JwksCacheInterface $cache = null, bool $allowInsecureHttp = false, bool $allowUnsafeRedirectingClient = false, int $refreshCooldownSeconds = 30)`
- `public function clearCache(?string $jwksUri = null): void`
- `public function getKeys(string $jwksUri, bool $forceRefresh = false): Renesans\Jwt\Key\KeySet`

## `Renesans\Oidc\Client\JwksProviderInterface`

**interface** · namespace `Renesans\Oidc\Client`

**Methods**

- `public function clearCache(?string $jwksUri = null): void`
- `public function getKeys(string $jwksUri, bool $forceRefresh = false): Renesans\Jwt\Key\KeySet`

## `Renesans\Oidc\Client\JwksRefreshThrottleInterface`

**interface** · namespace `Renesans\Oidc\Client`

**Methods**

- `public function reserveRefresh(string $jwksUri, int $now, int $cooldownSeconds): bool`

## `Renesans\Oidc\Client\NonRedirectingHttpClientInterface`

**interface** · namespace `Renesans\Oidc\Client`

Marker for PSR-18 clients that never follow redirects internally. Implementations must return 3xx responses to the caller unchanged and must not re-send the request (including Authorization headers, client secrets or authorization codes) to a Location target. OIDC rejects every 3xx response from discovery, token, JWKS and UserInfo endpoints. This marker alone is not sufficient for custom OIDC HTTP clients: they must also implement AddressFilteringHttpClientInterface so the endpoint address policy is applied to every resolved IP. Otherwise OIDC rejects the client unless allowUnsafeRedirectingClient is explicitly enabled for development.

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Client\OidcAuthenticationResult`

**final readonly class** · namespace `Renesans\Oidc\Client`

**Properties**

- `public readonly ?array $userinfo`
- `public readonly Renesans\Oidc\Client\OidcClaims $claims`
- `public readonly Renesans\Oidc\Client\OidcToken $token`

**Methods**

- `public function __construct(Renesans\Oidc\Client\OidcToken $token, Renesans\Oidc\Client\OidcClaims $claims, ?array $userinfo = null)`
- `public function accessToken(): string`
- `public function idToken(): string`
- `public function idTokenClaims(): Renesans\Oidc\Client\OidcClaims`
- `public function refreshToken(): ?string`
- `public function subject(): ?string`
- `public function userinfo(): ?array`

## `Renesans\Oidc\Client\OidcAuthorizationRequest`

**final readonly class** · namespace `Renesans\Oidc\Client`

**Properties**

- `public readonly ?string $codeChallenge`
- `public readonly ?string $codeChallengeMethod`
- `public readonly ?string $codeVerifier`
- `public readonly ?string $redirectUri`
- `public readonly array $parameters`
- `public readonly array $scopes`
- `public readonly string $nonce`
- `public readonly string $state`
- `public readonly string $url`

**Methods**

- `public function __construct(string $url, string $state, string $nonce, ?string $codeVerifier = null, ?string $codeChallenge = null, ?string $codeChallengeMethod = null, array $scopes = [], ?string $redirectUri = null, array $parameters = [])`
- `public function getNonce(): string`
- `public function getState(): string`
- `public function getUrl(): string`

## `Renesans\Oidc\Client\OidcAuthorizationState`

**final readonly class** · namespace `Renesans\Oidc\Client`

**Properties**

- `public readonly ?int $maxAge`
- `public readonly ?string $codeVerifier`
- `public readonly ?string $nonce`
- `public readonly ?string $redirectUri`
- `public readonly array $scopes`
- `public readonly int $createdAt`
- `public readonly int $expiresAt`
- `public readonly string $state`

**Methods**

- `public function __construct(string $state, ?string $codeVerifier = null, ?string $redirectUri = null, array $scopes = [], ?string $nonce = null, int $createdAt = 0, int $expiresAt = 0, ?int $maxAge = null)`
- `public function isExpired(?int $now = null, int $leeway = 0): bool`

## `Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface`

**interface** · namespace `Renesans\Oidc\Client`

**Methods**

- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\Oidc\Client\OidcAuthorizationState`
- `public function save(Renesans\Oidc\Client\OidcAuthorizationState $state): void`

## `Renesans\Oidc\Client\OidcClaims`

**final readonly class** · namespace `Renesans\Oidc\Client`

- Реализует: `ArrayAccess`

**Methods**

- `public function __construct(array $claims)`
- `public function get(string $name, mixed $default = null): mixed`
- `public function getAudience(): array`
- `public function getExpiration(): ?int`
- `public function getInt(string $name, ?int $default = null): ?int`
- `public function getIssuedAt(): ?int`
- `public function getIssuer(): ?string`
- `public function getNonce(): ?string`
- `public function getString(string $name, ?string $default = null): ?string`
- `public function getSubject(): ?string`
- `public function has(string $name): bool`
- `public function offsetExists(mixed $offset): bool`
- `public function offsetGet(mixed $offset): mixed`
- `public function offsetSet(mixed $offset, mixed $value): void`
- `public function offsetUnset(mixed $offset): void`
- `public function toArray(): array`

## `Renesans\Oidc\Client\OidcClient`

**class** · namespace `Renesans\Oidc\Client`

**Methods**

- `public function __construct(Renesans\Oidc\Client\OidcOptions $options, Psr\Http\Client\ClientInterface $httpClient, ?Renesans\OAuth2\Client\OAuth2Client $oauth2Client = null, ?Renesans\Oidc\Client\DiscoveryClient $discovery = null, ?Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface $stateStore = null, ?Renesans\Oidc\Client\JwksProviderInterface $jwksFetcher = null, ?Closure $clock = null, bool $allowUnsafeRedirectingClient = false, ?Renesans\OAuth2\Client\RefreshLockInterface $refreshLock = null)`
- `public function buildEndSessionUrl(?string $idToken = null, ?string $postLogoutRedirectUri = null, ?string $state = null): ?string`
- `public function clearJwksCache(): void`
- `public function createAuthorizationUrl(?array $scopes = null, ?string $state = null, ?bool $usePkce = null, ?string $nonce = null, ?array $extraParams = []): Renesans\Oidc\Client\OidcAuthorizationRequest`
- `public function createPushedAuthorizationRequest(?array $scopes = null, ?string $state = null, ?bool $usePkce = null, ?string $nonce = null, ?array $extraParams = []): Renesans\OAuth2\Client\PushedAuthorizationRequest`
- `public function exchangeAuthorizationCode(string $code, string $state, array $extraParams = []): Renesans\Oidc\Client\OidcAuthenticationResult`
- `public function fetchUserInfo(Renesans\Oidc\Client\OidcToken|string $accessToken, ?string $expectedSubject = null): array`
- `public function getDiscovery(): Renesans\Oidc\Client\ProviderMetadata`
- `public function getOptions(): Renesans\Oidc\Client\OidcOptions`
- `public function getStateStore(): Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface`
- `public function oauth2Client(): ?Renesans\OAuth2\Client\OAuth2Client`
- `public function pushAuthorizationRequest(array $authorizationParams): Renesans\OAuth2\Client\PushedAuthorizationRequest`
- `public function refreshDiscovery(): Renesans\Oidc\Client\ProviderMetadata`
- `public function refreshToken(Renesans\Oidc\Client\OidcToken $token): Renesans\Oidc\Client\OidcToken`
- `public function verifyJarmResponse(string $jwt): Renesans\OAuth2\Client\JarmResponse`

## `Renesans\Oidc\Client\OidcDiscovery`

**final class** · namespace `Renesans\Oidc\Client`

- Наследует: `Renesans\Oidc\Client\DiscoveryClient`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Client\OidcOptions`

**readonly class** · namespace `Renesans\Oidc\Client`

**Cases / Constants**

- `public const AUTH_CLIENT_SECRET_BASIC = 'client_secret_basic'`
- `public const AUTH_CLIENT_SECRET_POST = 'client_secret_post'`
- `public const AUTH_NONE = 'none'`

**Properties**

- `public readonly ?Renesans\Jwt\Key\KeyInterface $dpopKey`
- `public readonly ?int $maxAge`
- `public readonly ?string $clientSecret`
- `public readonly ?string $postLogoutRedirectUri`
- `public readonly array $allowedEndpointHosts`
- `public readonly array $scopes`
- `public readonly bool $allowInsecureHttp`
- `public readonly bool $usePkce`
- `public readonly int $discoveryTtlSeconds`
- `public readonly int $leewaySeconds`
- `public readonly string $clientId`
- `public readonly string $issuer`
- `public readonly string $redirectUri`
- `public readonly string $responseType`
- `public readonly string $tokenEndpointAuthMethod`

**Methods**

- `public function __construct(string $issuer, string $clientId, ?string $clientSecret, string $redirectUri, array $scopes = [0 => 'openid', 1 => 'profile', 2 => 'email'], string $responseType = 'code', bool $usePkce = true, int $leewaySeconds = 30, int $discoveryTtlSeconds = 3600, ?Closure $clock = null, ?int $maxAge = null, ?string $postLogoutRedirectUri = null, ?string $tokenEndpointAuthMethod = null, ?Renesans\Jwt\Key\KeyInterface $dpopKey = null, bool $allowInsecureHttp = false, array $allowedEndpointHosts = [])`
- `public function clock(): ?Closure`
- `public function now(): int`

## `Renesans\Oidc\Client\OidcToken`

**final readonly class** · namespace `Renesans\Oidc\Client`

**Properties**

- `public readonly ?array $rawResponse`
- `public readonly ?array $userinfo`
- `public readonly ?int $expiresAt`
- `public readonly ?string $refreshToken`
- `public readonly Renesans\Oidc\Client\OidcClaims $claims`
- `public readonly Renesans\Oidc\Client\OidcClaims $idTokenClaims`
- `public readonly array $scopes`
- `public readonly string $accessToken`
- `public readonly string $idToken`
- `public readonly string $tokenType`

**Methods**

- `public function __construct(string $accessToken, string $idToken, Renesans\Oidc\Client\OidcClaims $claims, string $tokenType = 'Bearer', ?string $refreshToken = null, ?int $expiresAt = null, array $scopes = [], ?array $userinfo = null, ?array $rawResponse = null)`
- `public function getClaims(): Renesans\Oidc\Client\OidcClaims`
- `public function getExpiresIn(?int $now = null): ?int`
- `public function getSubject(): ?string`
- `public function hasRefreshToken(): bool`
- `public function isExpired(?int $now = null, int $leeway = 0): bool`

## `Renesans\Oidc\Client\OpenIdConnectClient`

**final class** · namespace `Renesans\Oidc\Client`

- Наследует: `Renesans\Oidc\Client\OidcClient`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Client\PeekableOidcAuthorizationStateStoreInterface`

**interface** · namespace `Renesans\Oidc\Client`

- Расширяет интерфейсы: `Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface`

**Methods**

- `public function peek(string $state, ?int $now = null): ?Renesans\Oidc\Client\OidcAuthorizationState`

## `Renesans\Oidc\Client\PolicyAwareDiscoveryCacheInterface`

**interface** · namespace `Renesans\Oidc\Client`

Optional policy-aware extension of DiscoveryCacheInterface. Cached metadata is revalidated against the caller's current endpoint policy (allowedEndpointHosts / allowInsecureHttp) instead of trusting policy fields stored in the cache entry. DiscoveryClient uses this interface when the cache implements it, so a poisoned cache record with an expanded allowlist cannot bypass the current client options.

- Расширяет интерфейсы: `Renesans\Oidc\Client\DiscoveryCacheInterface`

**Methods**

- `public function getForPolicy(string $issuer, array $allowedEndpointHosts, bool $allowInsecureHttp, ?int $now = null): ?Renesans\Oidc\Client\ProviderMetadata`

## `Renesans\Oidc\Client\ProviderMetadata`

**readonly class** · namespace `Renesans\Oidc\Client`

**Properties**

- `public readonly ?array $scopesSupported`
- `public readonly ?string $deviceAuthorizationEndpoint`
- `public readonly ?string $endSessionEndpoint`
- `public readonly ?string $introspectionEndpoint`
- `public readonly ?string $pushedAuthorizationEndpoint`
- `public readonly ?string $revocationEndpoint`
- `public readonly ?string $userinfoEndpoint`
- `public readonly array $allowedEndpointHosts`
- `public readonly array $authorizationSigningAlgValuesSupported`
- `public readonly array $claimsSupported`
- `public readonly array $codeChallengeMethodsSupported`
- `public readonly array $dpopSigningAlgValuesSupported`
- `public readonly array $grantTypesSupported`
- `public readonly array $idTokenSigningAlgValuesSupported`
- `public readonly array $raw`
- `public readonly array $responseModesSupported`
- `public readonly array $responseTypesSupported`
- `public readonly array $subjectTypesSupported`
- `public readonly array $tokenEndpointAuthMethodsSupported`
- `public readonly bool $allowInsecureHttp`
- `public readonly bool $requestParameterSupported`
- `public readonly bool $requestUriParameterSupported`
- `public readonly bool $requirePushedAuthorizationRequests`
- `public readonly string $authorizationEndpoint`
- `public readonly string $issuer`
- `public readonly string $jwksUri`
- `public readonly string $tokenEndpoint`

**Methods**

- `public function __construct(string $issuer, string $authorizationEndpoint, string $tokenEndpoint, string $jwksUri, array $responseTypesSupported = [0 => 'code'], array $subjectTypesSupported = [0 => 'public'], array $idTokenSigningAlgValuesSupported = [0 => 'RS256'], ?string $userinfoEndpoint = null, ?string $revocationEndpoint = null, ?string $endSessionEndpoint = null, ?string $introspectionEndpoint = null, ?array $scopesSupported = null, array $tokenEndpointAuthMethodsSupported = [0 => 'client_secret_basic', 1 => 'client_secret_post', 2 => 'none'], array $codeChallengeMethodsSupported = [0 => 'S256'], array $claimsSupported = [], array $raw = [], ?string $pushedAuthorizationEndpoint = null, ?string $deviceAuthorizationEndpoint = null, array $grantTypesSupported = [0 => 'authorization_code', 1 => 'refresh_token', 2 => 'client_credentials'], array $responseModesSupported = [0 => 'query', 1 => 'fragment', 2 => 'form_post', 3 => 'query.jwt', 4 => 'fragment.jwt', 5 => 'form_post.jwt', 6 => 'jwt'], bool $requestParameterSupported = false, bool $requestUriParameterSupported = false, bool $requirePushedAuthorizationRequests = false, array $authorizationSigningAlgValuesSupported = [], array $dpopSigningAlgValuesSupported = [], array $allowedEndpointHosts = [], bool $allowInsecureHttp = false)`
- `public static function fromArray(array $data, string $expectedIssuer, array $allowedEndpointHosts = [], bool $allowInsecureHttp = false): Renesans\Oidc\Client\ProviderMetadata`
- `public function supportsCodeFlow(): bool`
- `public function supportsGrantType(string $grantType): bool`
- `public function supportsResponseMode(string $responseMode): bool`
- `public function supportsSigningAlgorithm(string $algorithm): bool`
- `public function toArray(): array`

## `Renesans\Oidc\Client\RedisDiscoveryCache`

**final class** · namespace `Renesans\Oidc\Client`

- Реализует: `Renesans\Oidc\Client\DiscoveryCacheInterface`, `Renesans\Oidc\Client\PolicyAwareDiscoveryCacheInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:oidc:discovery:', ?Closure $clock = null, int $ttlSeconds = 3600)`
- `public function clear(): void`
- `public function delete(string $issuer): void`
- `public function get(string $issuer, ?int $now = null): ?Renesans\Oidc\Client\ProviderMetadata`
- `public function getForPolicy(string $issuer, array $allowedEndpointHosts, bool $allowInsecureHttp, ?int $now = null): ?Renesans\Oidc\Client\ProviderMetadata` — Returns metadata only when its issuer matches the key and every endpoint satisfies the caller's current policy. Policy fields stored in the cache entry are ignored, so a poisoned entry with an expanded allowlist or allowInsecureHttp=true is rejected (and deleted) by default.
- `public function set(string $issuer, Renesans\Oidc\Client\ProviderMetadata $metadata, ?int $expiresAt = null): void`

## `Renesans\Oidc\Client\RedisJwksCache`

**final class** · namespace `Renesans\Oidc\Client`

- Реализует: `Renesans\Oidc\Client\JwksCacheInterface`, `Renesans\Oidc\Client\JwksRefreshThrottleInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:oidc:jwks:', ?Closure $clock = null, int $ttlSeconds = 3600)`
- `public function clear(): void`
- `public function delete(string $jwksUri): void`
- `public function get(string $jwksUri, ?int $now = null): ?Renesans\Jwt\Key\KeySet`
- `public function reserveRefresh(string $jwksUri, int $now, int $cooldownSeconds): bool`
- `public function set(string $jwksUri, Renesans\Jwt\Key\KeySet $keys, ?int $expiresAt = null): void`

## `Renesans\Oidc\Client\RedisOidcAuthorizationStateStore`

**final class** · namespace `Renesans\Oidc\Client`

- Реализует: `Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface`, `Renesans\Oidc\Client\PeekableOidcAuthorizationStateStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:oidc:state:', ?Closure $clock = null, ?string $encryptionKey = null, bool $allowPlaintext = false)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\Oidc\Client\OidcAuthorizationState`
- `public function peek(string $state, ?int $now = null): ?Renesans\Oidc\Client\OidcAuthorizationState`
- `public function save(Renesans\Oidc\Client\OidcAuthorizationState $state): void`

## `Renesans\Oidc\Client\TokenClient`

**final class** · namespace `Renesans\Oidc\Client`

**Methods**

- `public function __construct(Renesans\Oidc\Client\OidcOptions $options, Psr\Http\Client\ClientInterface $httpClient, ?Renesans\OAuth2\Client\DpopProofBuilder $dpopProofBuilder = null, bool $allowUnsafeRedirectingClient = false)`
- `public function request(string $endpoint, array $params): array`
- `public function requestEndpoint(string $endpoint, array $params): array`

## `Renesans\Oidc\Exception\DiscoveryException`

**final class** · namespace `Renesans\Oidc\Exception`

- Наследует: `Renesans\Oidc\Exception\OidcException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Exception\InvalidConfigurationException`

**final class** · namespace `Renesans\Oidc\Exception`

- Наследует: `Renesans\Oidc\Exception\OidcException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Exception\InvalidIdTokenException`

**final class** · namespace `Renesans\Oidc\Exception`

- Наследует: `Renesans\Oidc\Exception\OidcException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Exception\InvalidStateException`

**final class** · namespace `Renesans\Oidc\Exception`

- Наследует: `Renesans\Oidc\Exception\OidcException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Exception\JwksException`

**final class** · namespace `Renesans\Oidc\Exception`

- Наследует: `Renesans\Oidc\Exception\OidcException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Exception\OidcException`

**class** · namespace `Renesans\Oidc\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Exception\OidcProviderException`

**final class** · namespace `Renesans\Oidc\Exception`

- Наследует: `Renesans\Oidc\Exception\OidcException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, int $httpStatus = 0, ?string $error = null, ?string $errorDescription = null)`
- `public function getError(): ?string`
- `public function getErrorDescription(): ?string`
- `public function getHttpStatus(): int`

## `Renesans\Oidc\Exception\UserInfoException`

**final class** · namespace `Renesans\Oidc\Exception`

- Наследует: `Renesans\Oidc\Exception\OidcException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, int $httpStatus = 0, ?string $error = null)`
- `public function getError(): ?string`
- `public function getHttpStatus(): int`

## `Renesans\Oidc\Provider\DiscoveryHandler`

**final class** · namespace `Renesans\Oidc\Provider`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Renesans\Oidc\Provider\OidcProviderOptions $options, ?Renesans\OAuth2\Server\ServerOptions $oauth2Options = null)`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function metadata(): array`

## `Renesans\Oidc\Provider\IdTokenIssuer`

**class** · namespace `Renesans\Oidc\Provider`

**Methods**

- `public function __construct(Renesans\Oidc\Provider\OidcProviderOptions $options)`
- `public function issue(string $subject, string $clientId, array $scopes, ?string $nonce = null, ?string $accessToken = null, ?int $authTime = null, array $extraClaims = [], ?string $code = null): string`

## `Renesans\Oidc\Provider\InMemoryUserInfoProvider`

**final class** · namespace `Renesans\Oidc\Provider`

- Реализует: `Renesans\Oidc\Provider\UserInfoProviderInterface`

**Methods**

- `public function __construct(array $users = [], array $scopeClaims = [])`
- `public function addUser(string $subject, array $claims = []): void`
- `public function getClaims(string $subject, array $scopes, array $context = []): array`

## `Renesans\Oidc\Provider\JwkExporter`

**final class** · namespace `Renesans\Oidc\Provider`

**Methods**

- `public static function export(Renesans\Jwt\Key\KeyInterface $key, ?string $defaultAlgorithm = null, bool $includeDefaultAlgorithm = true): array`
- `public static function exportKeys(Renesans\Jwt\Key\KeyInterface|Renesans\Jwt\Key\KeySet $keys, ?string $defaultAlgorithm = null, bool $includeDefaultAlgorithm = true): array`

## `Renesans\Oidc\Provider\JwksHandler`

**final class** · namespace `Renesans\Oidc\Provider`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Renesans\Oidc\Provider\OidcProviderOptions $options)`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function jwks(): array`

## `Renesans\Oidc\Provider\OidcIdTokenProvider`

**final class** · namespace `Renesans\Oidc\Provider`

- Реализует: `Renesans\OAuth2\Server\Token\IdTokenProviderInterface`

**Methods**

- `public function __construct(Renesans\Oidc\Provider\IdTokenIssuer $issuer)`
- `public function issueForAuthorizationCode(Renesans\OAuth2\Server\Model\AuthorizationCode $code, string $accessToken, array $context = []): ?string`
- `public function issueForRefresh(Renesans\OAuth2\Server\Model\RefreshToken $refreshToken, string $accessToken, array $context = []): ?string`

## `Renesans\Oidc\Provider\OidcProvider`

**class** · namespace `Renesans\Oidc\Provider`

**Methods**

- `public function __construct(Renesans\Oidc\Provider\OidcProviderOptions $options, ?Renesans\OAuth2\Server\ServerOptions $oauth2Options = null)`
- `public function discoveryHandler(): Renesans\Oidc\Provider\DiscoveryHandler`
- `public function idTokenIssuer(): Renesans\Oidc\Provider\IdTokenIssuer`
- `public function idTokenProvider(): Renesans\Oidc\Provider\OidcIdTokenProvider`
- `public function jwksHandler(): Renesans\Oidc\Provider\JwksHandler`
- `public function metadata(): array`
- `public function oauth2Options(): Renesans\OAuth2\Server\ServerOptions`
- `public function oauth2OptionsWithIdToken(Renesans\OAuth2\Server\ServerOptions $options): Renesans\OAuth2\Server\ServerOptions`
- `public function options(): Renesans\Oidc\Provider\OidcProviderOptions`
- `public function serverOptions(): Renesans\OAuth2\Server\ServerOptions`
- `public function userInfoHandler(Renesans\OAuth2\Server\Store\AccessTokenStoreInterface $accessTokens, ?Renesans\OAuth2\Server\ServerOptions $oauth2Options = null): Renesans\Oidc\Provider\UserInfoHandler`

## `Renesans\Oidc\Provider\OidcProviderOptions`

**readonly class** · namespace `Renesans\Oidc\Provider`

**Cases / Constants**

- `public const DEFAULT_CLAIMS = [0 => 'sub', 1 => 'iss', 2 => 'aud', 3 => 'exp', 4 => 'iat', 5 => 'auth_time', 6 => 'nonce', 7 => 'at_hash', 8 => 'c_hash', 9 => 'name', 10 => 'email']`

**Properties**

- `public readonly ?Renesans\Jwt\JwtManager $authorizationResponseJwtManager`
- `public readonly Renesans\Jwt\JwtManager $idTokenManager`
- `public readonly Renesans\Jwt\Key\KeyInterface|Renesans\Jwt\Key\KeySet $jwksKeys`
- `public readonly Renesans\Oidc\Provider\UserInfoProviderInterface $userInfoProvider`
- `public readonly array $allowedScopes`
- `public readonly array $claimsSupported`
- `public readonly bool $allowPlainPkce`
- `public readonly bool $requestParameterSupported`
- `public readonly bool $requestUriParameterSupported`
- `public readonly bool $requirePushedAuthorizationRequests`
- `public readonly int $idTokenTtl`
- `public readonly string $authorizationEndpoint`
- `public readonly string $deviceAuthorizationEndpoint`
- `public readonly string $deviceVerificationEndpoint`
- `public readonly string $discoveryCacheControl`
- `public readonly string $endSessionEndpoint`
- `public readonly string $introspectionEndpoint`
- `public readonly string $issuer`
- `public readonly string $jwksUri`
- `public readonly string $pushedAuthorizationEndpoint`
- `public readonly string $revocationEndpoint`
- `public readonly string $signingAlgorithm`
- `public readonly string $subjectType`
- `public readonly string $tokenEndpoint`
- `public readonly string $userInfoEndpoint`

**Methods**

- `public function __construct(string $issuer, Renesans\Jwt\JwtManager $idTokenManager, Renesans\Oidc\Provider\UserInfoProviderInterface $userInfoProvider, Renesans\Jwt\Key\KeyInterface|Renesans\Jwt\Key\KeySet $jwksKeys, string $signingAlgorithm = 'RS256', int $idTokenTtl = 3600, array $allowedScopes = [0 => 'openid', 1 => 'profile', 2 => 'email'], array $claimsSupported = self::DEFAULT_CLAIMS, string $subjectType = 'public', ?string $authorizationEndpoint = null, ?string $tokenEndpoint = null, ?string $userInfoEndpoint = null, ?string $jwksUri = null, ?string $revocationEndpoint = null, ?string $introspectionEndpoint = null, ?string $endSessionEndpoint = null, string $discoveryCacheControl = 'public, max-age=3600', ?Closure $clock = null, ?string $pushedAuthorizationEndpoint = null, ?string $deviceAuthorizationEndpoint = null, ?string $deviceVerificationEndpoint = null, bool $requirePushedAuthorizationRequests = false, bool $allowInsecureHttp = false, bool $allowPlainPkce = false, ?Renesans\Jwt\JwtManager $authorizationResponseJwtManager = null, bool $requestParameterSupported = false, bool $requestUriParameterSupported = false)`
- `public function clock(): ?Closure`
- `public static function fromKey(string $issuer, Renesans\Jwt\Key\KeyInterface $key, Renesans\Oidc\Provider\UserInfoProviderInterface $userInfoProvider, string $signingAlgorithm = 'RS256', ?Closure $clock = null, int $idTokenTtl = 3600, array $allowedScopes = [0 => 'openid', 1 => 'profile', 2 => 'email'], array $claimsSupported = self::DEFAULT_CLAIMS, bool $allowInsecureHttp = false): Renesans\Oidc\Provider\OidcProviderOptions`
- `public function jwksKeySet(): Renesans\Jwt\Key\KeySet`
- `public function now(): int`

## `Renesans\Oidc\Provider\OidcTokenService`

**final class** · namespace `Renesans\Oidc\Provider`

- Наследует: `Renesans\Oidc\Provider\IdTokenIssuer`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Provider\OpenIdConnectProvider`

**final class** · namespace `Renesans\Oidc\Provider`

- Наследует: `Renesans\Oidc\Provider\OidcProvider`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Oidc\Provider\UserInfoHandler`

**final class** · namespace `Renesans\Oidc\Provider`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Renesans\OAuth2\Server\Store\AccessTokenStoreInterface $accessTokens, Renesans\OAuth2\Server\ServerOptions $oauth2Options, Renesans\Oidc\Provider\UserInfoProviderInterface $userInfoProvider, ?Renesans\OAuth2\Server\Dpop\DpopReplayStoreInterface $dpopReplayStore = null)`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Oidc\Provider\UserInfoProviderInterface`

**interface** · namespace `Renesans\Oidc\Provider`

**Methods**

- `public function getClaims(string $subject, array $scopes, array $context = []): array`

## `Renesans\Oidc\Support\EndpointAddressPolicy`

**final class** · namespace `Renesans\Oidc\Support`

SSRF-safe address policy for OIDC endpoints (discovery, token, JWKS, userinfo). Only global unicast addresses are allowed. Loopback addresses are permitted solely when allowInsecureHttp is explicitly enabled for local development.

**Methods**

- `public static function isAllowedAddress(string $ip, bool $allowInsecureHttp): bool`
- `public static function isAllowedHost(string $host, bool $allowInsecureHttp): bool`
- `public static function isBlockedIp(string $ip): bool`

## `Renesans\Oidc\Support\Url`

**final class** · namespace `Renesans\Oidc\Support`

**Methods**

- `public static function appendQuery(string $uri, array $query): string`
- `public static function hostMatches(string $host, string $expected): bool`
- `public static function hostOf(string $url): ?string`
- `public static function isHostInPatterns(string $host, array $patterns): bool`
- `public static function isHttpUrl(string $url, bool $allowInsecureHttp = false): bool`
- `public static function isLoopbackHost(string $host): bool`
- `public static function isRedirectUri(string $uri): bool`
- `public static function normalizeEndpointHosts(array $hosts): array`
- `public static function normalizeIssuer(string $issuer, bool $allowInsecureHttp = false): string`

