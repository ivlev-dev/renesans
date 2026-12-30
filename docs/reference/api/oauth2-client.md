# Пакет `renesans/oauth2-client`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\OAuth2\Client`, `Renesans\OAuth2\Client\Exception`. Публичных типов: 32.

## `Renesans\OAuth2\Client\AddressFilteringHttpClientInterface`

**interface** · namespace `Renesans\OAuth2\Client`

**Methods**

- `public function withAddressFilter(Closure $addressFilter): Psr\Http\Client\ClientInterface`

## `Renesans\OAuth2\Client\AuthorizationRequest`

**final readonly class** · namespace `Renesans\OAuth2\Client`

**Properties**

- `public readonly ?string $codeChallenge`
- `public readonly ?string $codeChallengeMethod`
- `public readonly ?string $codeVerifier`
- `public readonly ?string $dpopJkt`
- `public readonly ?string $nonce`
- `public readonly ?string $redirectUri`
- `public readonly array $parameters`
- `public readonly array $scopes`
- `public readonly string $state`
- `public readonly string $url`

**Methods**

- `public function __construct(string $url, string $state, ?string $codeVerifier = null, ?string $codeChallenge = null, array $scopes = [], ?string $redirectUri = null, ?string $nonce = null, ?string $codeChallengeMethod = null, ?string $dpopJkt = null, array $parameters = [])`
- `public static function buildAuthorizationUrl(Renesans\OAuth2\Client\OAuth2ClientOptions $options, ?array $scopes = null, callable|string|null $state = null, ?string $nonce = null, bool $usePkce = true, array $extraParams = [], ?string $dpopJkt = null): Renesans\OAuth2\Client\AuthorizationRequest`
- `public function getState(): string`
- `public function getUrl(): string`

## `Renesans\OAuth2\Client\AuthorizationState`

**final readonly class** · namespace `Renesans\OAuth2\Client`

**Properties**

- `public readonly ?string $codeVerifier`
- `public readonly ?string $nonce`
- `public readonly ?string $redirectUri`
- `public readonly array $scopes`
- `public readonly int $createdAt`
- `public readonly int $expiresAt`
- `public readonly string $state`

**Methods**

- `public function __construct(string $state, ?string $codeVerifier = null, ?string $redirectUri = null, array $scopes = [], ?string $nonce = null, int $createdAt = 0, int $expiresAt = 0)`
- `public function isExpired(?int $now = null, int $leeway = 0): bool`

## `Renesans\OAuth2\Client\AuthorizationStateStoreInterface`

**interface** · namespace `Renesans\OAuth2\Client`

**Methods**

- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\OAuth2\Client\AuthorizationState`
- `public function save(Renesans\OAuth2\Client\AuthorizationState $state): void`

## `Renesans\OAuth2\Client\DeviceAuthorization`

**final readonly class** · namespace `Renesans\OAuth2\Client`

**Properties**

- `public readonly ?array $rawResponse`
- `public readonly ?string $verificationUriComplete`
- `public readonly int $expiresAt`
- `public readonly int $expiresIn`
- `public readonly int $interval`
- `public readonly string $deviceCode`
- `public readonly string $userCode`
- `public readonly string $verificationUri`

**Methods**

- `public function __construct(string $deviceCode, string $userCode, string $verificationUri, ?string $verificationUriComplete, int $expiresIn, int $interval, int $expiresAt, ?array $rawResponse = null)`
- `public static function fromResponse(array $data, int $now = 0): Renesans\OAuth2\Client\DeviceAuthorization`
- `public function getExpiresIn(?int $now = null): int`
- `public function isExpired(?int $now = null): bool`

## `Renesans\OAuth2\Client\DpopProofBuilder`

**final class** · namespace `Renesans\OAuth2\Client`

**Methods**

- `public function __construct(Renesans\Jwt\Key\KeyInterface $key, ?Renesans\Jwt\Algorithm $algorithm = null)`
- `public function algorithm(): Renesans\Jwt\Algorithm`
- `public function build(string $method, string $url, ?string $accessToken = null, ?string $nonce = null, ?int $now = null, ?string $jti = null): string`
- `public function jwk(): array`
- `public static function normalizeHtu(string $url): ?string`
- `public function thumbprint(): string`

## `Renesans\OAuth2\Client\Exception\AccessDeniedException`

**final class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `Renesans\OAuth2\Client\Exception\TokenRequestException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(?string $errorDescription = null, ?int $statusCode = null)`

## `Renesans\OAuth2\Client\Exception\DeviceAuthorizationPendingException`

**final class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `Renesans\OAuth2\Client\Exception\TokenRequestException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(?string $errorDescription = null, ?int $statusCode = null)`

## `Renesans\OAuth2\Client\Exception\ExpiredTokenException`

**final class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `Renesans\OAuth2\Client\Exception\TokenRequestException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(?string $errorDescription = null, ?int $statusCode = null)`

## `Renesans\OAuth2\Client\Exception\InvalidConfigurationException`

**final class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `Renesans\OAuth2\Client\Exception\OAuth2ClientException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\OAuth2\Client\Exception\InvalidStateException`

**final class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `Renesans\OAuth2\Client\Exception\OAuth2ClientException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\OAuth2\Client\Exception\MissingRefreshTokenException`

**final class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `Renesans\OAuth2\Client\Exception\OAuth2ClientException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\OAuth2\Client\Exception\OAuth2ClientException`

**class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\OAuth2\Client\Exception\OAuth2ServerErrorException`

**class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `Renesans\OAuth2\Client\Exception\OAuth2ClientException`
- Реализует: `Stringable`, `Throwable`

**Properties**

- `public readonly ?int $statusCode`
- `public readonly ?string $error`
- `public readonly ?string $errorDescription`

**Methods**

- `public function __construct(string $message = 'OAuth2 server error', ?int $statusCode = null, ?string $error = null, ?string $errorDescription = null, ?Throwable $previous = null)`

## `Renesans\OAuth2\Client\Exception\SlowDownException`

**final class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `Renesans\OAuth2\Client\Exception\TokenRequestException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(?string $errorDescription = null, ?int $statusCode = null)`

## `Renesans\OAuth2\Client\Exception\TokenRequestException`

**class** · namespace `Renesans\OAuth2\Client\Exception`

- Наследует: `Renesans\OAuth2\Client\Exception\OAuth2ClientException`
- Реализует: `Stringable`, `Throwable`

**Properties**

- `public readonly ?int $statusCode`
- `public readonly ?string $error`
- `public readonly ?string $errorDescription`

**Methods**

- `public function __construct(string $message = 'Token request failed', ?string $error = null, ?string $errorDescription = null, ?int $statusCode = null, ?Throwable $previous = null)`

## `Renesans\OAuth2\Client\InMemoryAuthorizationStateStore`

**final class** · namespace `Renesans\OAuth2\Client`

- Реализует: `Renesans\OAuth2\Client\AuthorizationStateStoreInterface`, `Renesans\OAuth2\Client\PeekableAuthorizationStateStoreInterface`

**Methods**

- `public function __construct(int $ttl = 600)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\OAuth2\Client\AuthorizationState`
- `public function count(?int $now = null): int`
- `public function peek(string $state, ?int $now = null): ?Renesans\OAuth2\Client\AuthorizationState`
- `public function save(Renesans\OAuth2\Client\AuthorizationState $state): void`

## `Renesans\OAuth2\Client\InMemoryTokenStore`

**final class** · namespace `Renesans\OAuth2\Client`

- Реализует: `Renesans\OAuth2\Client\TokenStoreInterface`

**Methods**

- `public function clear(string $key = 'default'): void`
- `public function get(string $key = 'default'): ?Renesans\OAuth2\Client\OAuth2Token`
- `public function has(string $key = 'default'): bool`
- `public function save(Renesans\OAuth2\Client\OAuth2Token $token, string $key = 'default'): void`

## `Renesans\OAuth2\Client\InProcessRefreshLock`

**final class** · namespace `Renesans\OAuth2\Client`

- Реализует: `Renesans\OAuth2\Client\RefreshLockInterface`

**Methods**

- `public function acquire(string $key, int $timeoutSeconds): bool`
- `public function release(string $key): void`

## `Renesans\OAuth2\Client\JarmResponse`

**final readonly class** · namespace `Renesans\OAuth2\Client`

**Properties**

- `public readonly ?string $code`
- `public readonly ?string $error`
- `public readonly ?string $errorDescription`
- `public readonly ?string $state`
- `public readonly array $claims`

**Methods**

- `public function __construct(array $claims, ?string $code, ?string $state, ?string $error, ?string $errorDescription)`
- `public static function extractResponseParameter(array $parameters): string`
- `public static function verify(string $jwt, Renesans\Jwt\Key\KeySet $keys, string $issuer, string $clientId, int $now, int $leeway = 30): Renesans\OAuth2\Client\JarmResponse`

## `Renesans\OAuth2\Client\NonRedirectingHttpClientInterface`

**interface** · namespace `Renesans\OAuth2\Client`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\OAuth2\Client\OAuth2Client`

**final class** · namespace `Renesans\OAuth2\Client`

**Methods**

- `public function __construct(Renesans\OAuth2\Client\OAuth2ClientOptions $options, Psr\Http\Client\ClientInterface $httpClient, ?Renesans\OAuth2\Client\AuthorizationStateStoreInterface $stateStore = null, ?Renesans\OAuth2\Client\TokenStoreInterface $tokenStore = null, ?Closure $clock = null, ?Renesans\OAuth2\Client\RefreshLockInterface $refreshLock = null)`
- `public function clientCredentials(?array $scopes = null): Renesans\OAuth2\Client\OAuth2Token`
- `public function createAuthorizationUrl(?array $scopes = null, ?string $state = null, ?string $nonce = null, bool $usePkce = true, ?array $extraParams = []): Renesans\OAuth2\Client\AuthorizationRequest`
- `public function createPushedAuthorizationRequest(?array $scopes = null, ?string $state = null, ?string $nonce = null, bool $usePkce = true, ?array $extraParams = []): Renesans\OAuth2\Client\PushedAuthorizationRequest`
- `public function exchangeAuthorizationCode(string $code, string $state, ?array $extraParams = []): Renesans\OAuth2\Client\OAuth2Token`
- `public function getDpopProofBuilder(): ?Renesans\OAuth2\Client\DpopProofBuilder`
- `public function getOptions(): Renesans\OAuth2\Client\OAuth2ClientOptions`
- `public function getStateStore(): Renesans\OAuth2\Client\AuthorizationStateStoreInterface`
- `public function getTokenStore(): ?Renesans\OAuth2\Client\TokenStoreInterface`
- `public function introspectToken(string $token, string $tokenTypeHint = 'access_token'): array`
- `public function parseJarmResponse(string $jwt, Renesans\Jwt\Key\KeySet $keys, ?string $issuer = null): Renesans\OAuth2\Client\JarmResponse`
- `public function pollDeviceToken(Renesans\OAuth2\Client\DeviceAuthorization|string $deviceCode): Renesans\OAuth2\Client\OAuth2Token`
- `public function pushAuthorizationRequest(array $authorizationParams): Renesans\OAuth2\Client\PushedAuthorizationRequest`
- `public function refreshToken(Renesans\OAuth2\Client\OAuth2Token|string $token, ?array $scopes = null): Renesans\OAuth2\Client\OAuth2Token`
- `public function revokeToken(Renesans\OAuth2\Client\OAuth2Token|string $token, string $tokenTypeHint = 'access_token'): void`
- `public function sendAuthorizedRequest(Psr\Http\Message\RequestInterface $request, ?Renesans\OAuth2\Client\OAuth2Token $token = null, bool $refreshIfExpired = true): Psr\Http\Message\ResponseInterface`
- `public function startDeviceAuthorization(?array $scopes = null): Renesans\OAuth2\Client\DeviceAuthorization`
- `public function waitForDeviceToken(Renesans\OAuth2\Client\DeviceAuthorization $authorization, ?callable $sleeper = null, ?int $maxAttempts = null): Renesans\OAuth2\Client\OAuth2Token`

## `Renesans\OAuth2\Client\OAuth2ClientOptions`

**final readonly class** · namespace `Renesans\OAuth2\Client`

**Cases / Constants**

- `public const AUTH_CLIENT_SECRET_BASIC = 'client_secret_basic'`
- `public const AUTH_CLIENT_SECRET_POST = 'client_secret_post'`
- `public const AUTH_NONE = 'none'`

**Properties**

- `public readonly ?Closure $clock`
- `public readonly ?Renesans\Jwt\Key\KeyInterface $dpopKey`
- `public readonly ?string $clientSecret`
- `public readonly ?string $deviceAuthorizationEndpoint`
- `public readonly ?string $introspectionEndpoint`
- `public readonly ?string $pushedAuthorizationEndpoint`
- `public readonly ?string $redirectUri`
- `public readonly ?string $revocationEndpoint`
- `public readonly array $defaultHeaders`
- `public readonly array $scopes`
- `public readonly bool $allowInsecureHttp`
- `public readonly bool $allowUnsafeRedirectingClient`
- `public readonly int $leeway`
- `public readonly string $authorizationEndpoint`
- `public readonly string $clientId`
- `public readonly string $tokenEndpoint`
- `public readonly string $tokenEndpointAuthMethod`

**Methods**

- `public function __construct(string $clientId, ?string $clientSecret, ?string $redirectUri, string $authorizationEndpoint, string $tokenEndpoint, ?string $revocationEndpoint = null, ?string $introspectionEndpoint = null, array $scopes = [], ?string $tokenEndpointAuthMethod = null, array $defaultHeaders = [], int $leeway = 30, ?Closure $clock = null, ?Renesans\Jwt\Key\KeyInterface $dpopKey = null, ?string $pushedAuthorizationEndpoint = null, ?string $deviceAuthorizationEndpoint = null, bool $allowInsecureHttp = false, bool $allowUnsafeRedirectingClient = false)`
- `public function now(): int`
- `public function withLeeway(int $leeway): Renesans\OAuth2\Client\OAuth2ClientOptions`
- `public function withRedirectUri(?string $redirectUri): Renesans\OAuth2\Client\OAuth2ClientOptions`
- `public function withScopes(array $scopes): Renesans\OAuth2\Client\OAuth2ClientOptions`
- `public function withTokenEndpointAuthMethod(string $method): Renesans\OAuth2\Client\OAuth2ClientOptions`

## `Renesans\OAuth2\Client\OAuth2Token`

**final readonly class** · namespace `Renesans\OAuth2\Client`

**Properties**

- `public readonly ?array $rawResponse`
- `public readonly ?int $expiresAt`
- `public readonly ?string $refreshToken`
- `public readonly array $scopes`
- `public readonly string $accessToken`
- `public readonly string $tokenType`

**Methods**

- `public function __construct(string $accessToken, string $tokenType = 'Bearer', ?string $refreshToken = null, ?int $expiresAt = null, array $scopes = [], ?array $rawResponse = null)`
- `public static function fromResponse(array $data, ?int $now = null, array $fallbackScopes = []): Renesans\OAuth2\Client\OAuth2Token`
- `public function getExpiresIn(?int $now = null): ?int`
- `public function hasRefreshToken(): bool`
- `public function isExpired(?int $now = null, int $leeway = 0): bool`
- `public function toArray(): array`
- `public function withAccessToken(string $accessToken, ?int $expiresAt = null): Renesans\OAuth2\Client\OAuth2Token`
- `public function withRefreshToken(?string $refreshToken): Renesans\OAuth2\Client\OAuth2Token`
- `public function withScopes(array $scopes): Renesans\OAuth2\Client\OAuth2Token`
- `public function withTokens(string $accessToken, ?string $refreshToken = null, ?int $expiresAt = null, ?string $tokenType = null, ?array $scopes = null, ?array $rawResponse = null): Renesans\OAuth2\Client\OAuth2Token`

## `Renesans\OAuth2\Client\PeekableAuthorizationStateStoreInterface`

**interface** · namespace `Renesans\OAuth2\Client`

- Расширяет интерфейсы: `Renesans\OAuth2\Client\AuthorizationStateStoreInterface`

**Methods**

- `public function peek(string $state, ?int $now = null): ?Renesans\OAuth2\Client\AuthorizationState`

## `Renesans\OAuth2\Client\Pkce`

**final class** · namespace `Renesans\OAuth2\Client`

**Methods**

- `public static function base64UrlDecode(string $data): string`
- `public static function base64UrlEncode(string $data): string`
- `public static function challengePlain(string $verifier): string`
- `public static function challengeS256(string $verifier): string`
- `public static function generateVerifier(int $bytes = 32): string`

## `Renesans\OAuth2\Client\PushedAuthorizationRequest`

**final readonly class** · namespace `Renesans\OAuth2\Client`

**Properties**

- `public readonly ?array $rawResponse`
- `public readonly ?string $authorizationUrl`
- `public readonly int $expiresAt`
- `public readonly int $expiresIn`
- `public readonly string $requestUri`

**Methods**

- `public function __construct(string $requestUri, int $expiresIn, int $expiresAt, ?string $authorizationUrl = null, ?array $rawResponse = null)`
- `public static function fromResponse(array $data, int $now = 0, ?string $authorizationUrl = null): Renesans\OAuth2\Client\PushedAuthorizationRequest`
- `public function isExpired(?int $now = null): bool`

## `Renesans\OAuth2\Client\RedisAuthorizationStateStore`

**final class** · namespace `Renesans\OAuth2\Client`

- Реализует: `Renesans\OAuth2\Client\AuthorizationStateStoreInterface`, `Renesans\OAuth2\Client\PeekableAuthorizationStateStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:oauth2:state:', ?Closure $clock = null, int $ttl = 600, ?string $encryptionKey = null, bool $allowPlaintext = false)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\OAuth2\Client\AuthorizationState`
- `public function peek(string $state, ?int $now = null): ?Renesans\OAuth2\Client\AuthorizationState`
- `public function save(Renesans\OAuth2\Client\AuthorizationState $state): void`

## `Renesans\OAuth2\Client\RedisTokenStore`

**final class** · namespace `Renesans\OAuth2\Client`

- Реализует: `Renesans\OAuth2\Client\TokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:oauth2:token:', ?Closure $clock = null, int $refreshTokenTtl = 2592000, ?string $encryptionKey = null, bool $allowPlaintext = false)`
- `public function clear(string $key = 'default'): void`
- `public function get(string $key = 'default'): ?Renesans\OAuth2\Client\OAuth2Token`
- `public function has(string $key = 'default'): bool`
- `public function save(Renesans\OAuth2\Client\OAuth2Token $token, string $key = 'default'): void`

## `Renesans\OAuth2\Client\RefreshLockInterface`

**interface** · namespace `Renesans\OAuth2\Client`

**Methods**

- `public function acquire(string $key, int $timeoutSeconds): bool`
- `public function release(string $key): void`

## `Renesans\OAuth2\Client\SensitivePayloadCipher`

**final class** · namespace `Renesans\OAuth2\Client`

**Methods**

- `public static function decode(string $payload, ?string $key): ?string`
- `public static function encode(string $payload, ?string $key): string`
- `public static function validateConfiguration(?string $key, bool $allowPlaintext, string $context): void`

## `Renesans\OAuth2\Client\TokenStoreInterface`

**interface** · namespace `Renesans\OAuth2\Client`

**Methods**

- `public function clear(string $key = 'default'): void`
- `public function get(string $key = 'default'): ?Renesans\OAuth2\Client\OAuth2Token`
- `public function save(Renesans\OAuth2\Client\OAuth2Token $token, string $key = 'default'): void`

