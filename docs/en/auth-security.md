# Authentication and security

Renesans provides a complete API auth stack: password hashing, session/cookie/CSRF protection,
JWT, API tokens, Gate/policies, 2FA (TOTP/HOTP), WebAuthn/passkeys, OAuth2 server/client, OIDC,
rate limiting, security headers/CSP and trusted proxy/IP resolution. SQL adapters are split into
`renesans/auth-storage-auth`, `-oauth2-server`, `-oauth2-client`, `-oidc`, `-webauthn`,
`-two-factor`, `-rate-limit` (core `renesans/auth-storage` keeps `AuthSchema`/`TableNames`/`Dialect`/
`AbstractDatabaseStore`; old `Renesans\AuthStorage\Database*` FQCN remain BC aliases when the
adapter is installed). Shared auth contracts live in `renesans/auth-contracts`
(`Renesans\Auth\Contracts\{UserInterface,AuthException,AuthorizationException}`, BC aliases for old
`Renesans\Auth\*` names), authorization/RBAC and `Gate` live in `renesans/auth-rbac`
(`Renesans\Auth\Rbac\*`; old `Renesans\Auth\Gate` is a BC alias) and both are required transitively
by `renesans/auth`. Audit events live in `renesans/auth-audit` (`Renesans\Auth\Audit`), passkeys
integration in `renesans/auth-passkeys` (`Renesans\Auth\Passkeys\*`, BC aliases for
`Renesans\Auth\Passkey*`).

## Passwords

```php
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordPolicy;

$hasher = new PasswordHasher(); // Argon2id by default (64 MiB, 4 passes, 2 threads)
$hash = $hasher->hash('Str0ng!Passw0rd');
$valid = $hasher->verify('Str0ng!Passw0rd', $hash);
$newHash = $hasher->verifyAndRehash('Str0ng!Passw0rd', $hash);

$policy = new PasswordPolicy(); // default: min 8, upper+lower+digit
$result = $policy->validate('Str0ng!Passw0rd');
```

`PasswordHasher` supports Argon2id and legacy Argon2i/bcrypt (`PasswordHasherOptions`), `verifyDummy()`
against timing attacks, and `PasswordPolicy::bcryptCompatible()` limits to 72 bytes.
For bcrypt `PasswordHasher::hash()` throws `PasswordException` for passwords longer than 72 bytes
(PHP 8.6 no longer truncates silently); use `PasswordPolicy::forHasher($hasher)` /
`fromHasherOptions($options)` (bcrypt → `maxBytes: 72`), while `PasswordPolicy::defaults()` has no
byte limit for Argon2id. `PasswordResetManager` defaults to `PasswordPolicy::forHasher($hasher)`.
`PasswordAlgorithm::isAvailable()` probes the PHP build (Argon2i tests are skipped when unavailable;
Argon2id remains the default).

Password reset and email verification are anti-enumeration: for an unknown user ID
`PasswordResetManager::request()` / `EmailVerificationManager::request()` perform the same
token generation and store operation sequence (`save()` + exactly one `deleteByTokenHash()` — for
an unknown user the transient token is removed, for a known user a non-matching probe hash is
deleted while the real token remains) and return the same result shape (audited as failure).
Tokens are one-time SHA-256 hashes; `consume` is atomic.

## AuthManager, guards and middleware

```php
use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\JwtGuard;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RequireAuthMiddleware;
use Renesans\Auth\SessionGuard;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Password\PasswordHasher;

$hasher = new PasswordHasher();
$provider = new InMemoryUserProvider();
$provider->add(
    new GenericUser('user-1', $hasher->hash('Secret123'), ['editor'], ['posts.update'], ['email' => 'a@example.com']),
    ['email' => 'a@example.com'],
);

$jwt = new JwtManager(new HmacKey('0123456789abcdef0123456789abcdef'));
$guard = new JwtGuard($provider, $jwt);
$manager = new AuthManager(new SessionGuard($provider), new PasswordAuthenticator($provider, $hasher), $jwt);

$authMiddleware = new AuthMiddleware($manager);
$requireAuth = new RequireAuthMiddleware();
```

Order middleware: `CookieMiddleware (optional) → SessionMiddleware → AuthMiddleware →
RequireAuthMiddleware / RequireAbilityMiddleware / RequireRoleMiddleware → handler`. `AuthContext`
(request attribute `AuthContext::class`) exposes `user()`, `id()`, `guard()`, `viaRemember()`,
`hasRole()`, `hasPermission()`, `can()`, `cannot()`, `authorize()`. Unauthorized responses are `401`;
insufficient role/ability is `403`.

### JWT

`JwtManager` supports HS*, RS*, ES*, EdDSA, `KeySet`/`JwkSet`, `iss`/`aud`/`nbf`/`iat` validation,
leeway and revocation (`InMemoryJwtRevocation`; custom `JwtRevocationInterface` for shared stores).
**`exp` is mandatory by default** (`JwtOptions::$requireExpiration = true`): a signed token without
`exp` is rejected with `InvalidClaimException`. The check can only be relaxed explicitly via
`requireExpiration: false` in `JwtOptions`/`JwtValidationOptions`. **`alg` and `typ` are pinned**:
unknown `alg`, `none`, or mismatch with `JwtOptions::$algorithm` are rejected
(`UnsupportedAlgorithmException`); when `JwtOptions::$typ` is configured (default `JWT`), the header
`typ` is required and compared case-insensitively (`typ: null` disables this check explicitly).
`JwtGuard::issueToken()` with `ttl = 0`/`null` creates a token without `exp`, which default
validation rejects — prefer short positive TTLs. `JwtGuard` is stateless: `login()`/`logout()`
throw `AuthenticationException`.

### Sessions, cookies, CSRF

`SessionMiddleware` + `SessionManager` (`InMemorySessionStore`, `FileSessionStore`,
`RedisSessionStore`) maintain sessions with TTL/idle/absolute timeouts, flash data and CSRF token.
`CookieJar`/`CookieMiddleware`/`CookieSigner` manage signed cookies; `Cookie` defaults are now
`HttpOnly`, `SameSite=Lax` and **`Secure: true`** (pass `secure: false` explicitly for HTTP dev;
`partitioned: true` requires `secure: true`). `CookieSigner::signCookie()` always emits v2 tokens
bound to cookie name/path/domain/purpose; `verifyCookie()` accepts only v2 by default, with explicit
opt-in `allowLegacyV1: true` (and optional `legacyV1Until`) for migration (disabled for non-empty
`purpose`); raw `sign()`/`verify()`
without context remain v1. During rolling deploys old nodes cannot verify v2 cookies.
`CsrfMiddleware` requires `X-CSRF-Token` or form `_token` for unsafe methods
(`POST`/`PUT`/`PATCH`/`DELETE`) and returns JSON `403` on failure. `SessionGuard::login()`/`logout()`
now call `regenerateCsrfToken()` automatically; clients must fetch/apply the new token (or use
`CsrfMiddleware::rotate()` in custom 2FA/passkey flows).

### API tokens

`ApiTokenManager` issues `<prefix><selector>.<secret>` tokens (default prefix `rnsp_`), stores only
selector and `sha256(plain)`. `ApiTokenOptions::$defaultTtl` defaults to 30 days (`2592000`; explicit
`null` disables expiry; previously the default was `null`). `ApiTokenGuard` accepts
`Authorization: Bearer rnsp_...` or `X-API-Key: rnsp_...`; `AuthContext` guard is `api`. Token
permissions intersect with ability callbacks/policies and user/RBAC permissions in `Gate`
(`Renesans\Auth\Rbac\Gate`; BC alias `Renesans\Auth\Gate`) / `RequireAbilityMiddleware`; ability
callbacks and policies are authoritative and `allowsPermission()` is only a fallback. `hasRole()`
for an API token requires `role:<role>` or `*`. An empty permission list means no abilities (not
wildcard). Stores: `InMemoryApiTokenStore`, `RedisApiTokenStore`, `DatabaseApiTokenStore`; tokens
are revoked, not physically deleted.

### 2FA, passkeys, OAuth2/OIDC

- `TwoFactorLoginService` and `Renesans\Auth\Passkeys\PasskeyLoginService` (package
  `renesans/auth-passkeys`) integrate TOTP/HOTP 2FA and WebAuthn/passkeys with `AuthManager`
  (challenge TTL/attempt limits, session rotation, clone detection via `signCount`). Distributed
  stores: Redis/SQL (`auth-storage-two-factor`, `auth-storage-webauthn`).
  `TwoFactorManager::create()` without an explicit `$timeStepStore` throws
  `InsecureTimeStepStoreException` (fail-closed; per-process `InMemoryTimeStepStore` requires the
  explicit `TwoFactorOptions::allowInMemoryReplayProtection = true` opt-in for tests/single-process,
  use shared `RedisTimeStepStore`/`DatabaseTimeStepStore` in production). Active and pending TOTP
  secrets are encrypted at rest in `DatabaseTwoFactorStore`/`RedisTwoFactorStore` via
  `encrypt`/`decrypt` callbacks with AAD = `userId` + field; without callbacks secret operations
  fail closed (`TwoFactorException`) and legacy base64/plaintext secrets are not read (re-enroll).
  The skeleton wires callbacks to `Encrypter` from `APP_KEY` (>=32 chars; 2FA fails closed without
  the key). Legacy base64/plaintext TOTP secrets are not readable — users need re-enrollment (or a
  manual migration decrypting old secrets with the old key and saving them through callbacks).
  Recovery codes are stored as HMAC-SHA256 `r1$<salt>$<hmac>` with a pepper
  (`TwoFactorOptions::$recoveryPepper` / `RecoveryCodeOptions::$pepper`), while legacy Argon2
  hashes remain verifiable; new `r1$` hashes are not understood by older code. `verify*()`/
  `confirmEnrollment()` throw `TooManyAttemptsException` after the verification/enrollment throttle
  limits (`maxVerificationAttempts`/`maxEnrollmentAttempts`, default 10 per 60 s).
- Remember-me tokens are consumed atomically; consumed selectors are recorded as tombstones
  (`auth_remember_token_consumed` in SQL, consumed key in Redis/in-memory) and replaying one
  revokes all remember tokens of that user (`deleteForUser`). Existing databases must run
  `AuthSchema::upgrade($connection)` (idempotent; creates missing `auth_remember_token_consumed`,
  new columns and unique indexes; duplicate `user_id` rows are preserved with a warning unless
  `deduplicateUniqueIndexes: true` is passed explicitly).
- OAuth2 server: `authorization_code` with **mandatory PKCE for public clients**, **`S256` allowed
  by default; `plain` is rejected unless `allowPlainPkce: true`**; atomic refresh token rotation
  via `RefreshTokenStoreInterface::consumeByHash()` with reuse detection (`consumeByHash` must be
  atomic CAS/Lua in custom stores); client credentials; revocation; introspection is deny-by-default
  (`introspectionAllowCrossClient=false`: only the token's own client or explicit
  `introspectionClients` allowlist, otherwise `403 unauthorized_client`); `defaultScopes=[]`
  (least privilege: no implied scope when request omits `scope`); device verification requires CSRF
  for cookie sessions; PAR and device endpoints are rate-limited (60/60 s default);
  `requestObjectLeeway` defaults to `0`; JARM responses require `typ`; client secrets use
  Argon2id (legacy sha256 verifiable); refresh-token family revocation cascades; optional JWT
  access tokens; discovery.
- OAuth2 client: authorization code + PKCE (S256 challenge), refresh, client credentials, PAR,
  device grant, DPoP/JAR/JARM helpers. HTTPS-only endpoints (`allowInsecureHttp: true` only for
  loopback/dev); requires a non-redirecting/address-filtering PSR-18 client (or explicit dev
  `allowUnsafeRedirectingClient: true`); 3xx responses are rejected. `RedisTokenStore` refresh TTL
  defaults to 30 days; Redis state/token stores support optional `encryptionKey`.
- OIDC: relying party (discovery, code + PKCE/state/nonce, ID token JWKS validation, UserInfo
  requiring `sub` and matching the expected/ID-token subject or throwing `UserInfoException`,
  refresh, end session) and provider (`OidcProvider`, discovery, JWKS, UserInfo, ID token).
  Unknown-`kid` JWKS force-refresh is throttled by `refreshCooldownSeconds` (default 30 seconds,
  atomic Redis Lua cooldown for multi-process) against kid-storms. `DatabaseTokenStore` requires
  `encrypt`/`decrypt` callbacks and encrypts the token JSON (AEAD v2, AAD bound to `token_key`);
  without them the constructor fails closed (`InvalidArgumentException`, plaintext only with
  explicit `allowPlaintext: true`); legacy plaintext v1 records are still read and upgraded to v2
  on the next `save()`.
  **HTTPS-only:** `issuer` and all endpoints must use `https://` (no userinfo/fragment);
  `http://` is allowed only for loopback hosts and only with explicit `allowInsecureHttp: true`
  (dev). Endpoint hosts must match the issuer host or be listed in `allowedEndpointHosts`
  (`OidcOptions`, `ProviderMetadata`, `OidcProviderOptions`, `DiscoveryClient`).
  **Non-redirecting transport:** `renesans/oidc` requires `renesans/http-client`; `OidcClient`,
  `DiscoveryClient`, `TokenClient` and `JwksFetcher` wrap `HttpClient` with
  `followRedirects=false`/`maxRedirects=0` and the `EndpointAddressPolicy` address filter (global
  unicast only; loopback only with `allowInsecureHttp`, backed by `renesans/network-policy`),
  reject arbitrary PSR-18 clients unless they implement both `NonRedirectingHttpClientInterface`
  and `AddressFilteringHttpClientInterface` (`withAddressFilter()` receives the
  `EndpointAddressPolicy` filter; marker-only clients are rejected) or the explicit dev opt-in
  `allowUnsafeRedirectingClient: true` is set, and reject every `3xx` response without following
  `Location` or resending client secrets/codes/tokens. Cached or injected `ProviderMetadata` is
  revalidated against the requested issuer and current options; mismatches invalidate the cache
  entry (and delete poisoned records) and trigger fresh discovery. Policy-aware caches
  (`PolicyAwareDiscoveryCacheInterface::getForPolicy()`, implemented by `InMemoryDiscoveryCache`
  and `RedisDiscoveryCache`) ignore policy fields stored in the entry, validate under the caller's
  current options, and treat direct `get()` as the safe default policy (endpoints on the issuer
  host only, no `http://`).

### Rate limiting

`RateLimitMiddleware` with `FixedWindow`, `SlidingWindow`, `TokenBucket`; stores
`InMemoryRateLimitStore`, `RedisRateLimitStore` (atomic Lua), `DatabaseRateLimitStore`
(`renesans/auth-storage-rate-limit`); returns `429` with `Retry-After` and `RateLimit-*` headers.
Key resolvers include `Renesans\RateLimit\ClientIpRateLimitKeyResolver` (with trusted proxies;
old `Renesans\Security\ClientIpRateLimitKeyResolver` remains a BC alias; `renesans/security` no
longer depends on rate-limit), `UserOrIpKeyResolver`, `CallableKeyResolver`.
`RateLimitServiceProvider` forbids an implicit `memory` store in production (fail-closed): configure
a shared store (`redis`/`database`/`service`) or explicitly opt in with
`rate_limit.allow_implicit_memory => true` (an explicit `store => 'memory'` works without the flag).

## Security headers and trusted proxies

```php
use Renesans\Security\ClientIpResolver;
use Renesans\Security\CspBuilder;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\SecurityHeadersOptions;
use Renesans\Security\TrustedProxies;

$ipResolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8', '2001:db8::/32']));
$headers = new SecurityHeadersMiddleware(new SecurityHeadersOptions(
    csp: CspBuilder::strict(),
    cspNonceDirectives: ['script-src', 'style-src'],
    hstsPreload: true,
), $ipResolver);
```

Default headers: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy:
strict-origin-when-cross-origin`, COOP/CORP `same-origin`, `X-XSS-Protection: 0`, removal of
`Server`/`X-Powered-By`. HSTS is sent only for HTTPS/secure requests determined via
`TrustedProxies` (or set `hstsAlways: true` intentionally). CSP nonce is exposed via
`SecurityHeadersMiddleware::nonceFromRequest($request)` and request attributes
`CspNonce::class`/`ContentSecurityPolicy::class`. Existing handler headers are preserved unless
`overrideExisting: true`. `TrustedProxies`/`ClientIpResolver` parse `Forwarded`/`X-Forwarded-*`
right-to-left only from trusted proxies, ignoring spoofed values.

**Skeleton** wires `SecurityHeadersMiddleware` with `CspBuilder::strict()` and trusted proxies from
`auth.rate_limits.trusted_proxies`; it exposes `GET /health`, `/health/live`, `/health/ready` and
uses security headers on all API responses. Production checklist: `APP_ENV=production`,
`APP_DEBUG=false`, secure cookies, Argon2id, short JWT TTL, Redis/SQL stores for multi-worker,
CSRF on unsafe methods, HTTPS with HSTS on the edge, explicit trusted proxies.

## Additional hardening

- **CORS:** `CorsOptions(allowedOrigins: ['*'], allowCredentials: true)` throws
  `InvalidArgumentException` (fail-fast); wildcard is only valid without credentials, and with
  `allowCredentials: true` a concrete origin is returned.
- **WebSocket:** `HubOptions::allowAnonymous` defaults to `false`; `join()` without an authorizer
  is rejected (fail-closed). `Origin` is validated before `101`.
- **Webhooks:** `WebhookSigner` signs `"{webhookId}.{timestamp}.{raw_body}"` with HMAC-SHA256
  (`X-Webhook-Signature: v1=<hex>`, `hash_equals`); legacy signatures without ID require
  `allowLegacySignatures: true`. `WebhookConsumerVerifier` supports `WebhookReplayStoreInterface`
  (use a shared backend for multi-worker). Delivery rejects redirects/`3xx`, wraps `HttpClient`
  with disabled redirects and `addressFilter` IP pinning, and rejects arbitrary PSR-18 clients
  unless they implement `SafeWebhookHttpClientInterface` or `allowUnsafeRedirectingClient: true`
  is explicitly enabled (development only). `SafeWebhookUrlPolicy` remains fail-closed for
  private/loopback/metadata addresses and builds on the shared
  `Renesans\NetworkPolicy\IpAddressPolicy` (`renesans/network-policy`), which is also used by
  OIDC `EndpointAddressPolicy` and QUIC `FetchUrlPolicy` (global unicast allowlist; IPv4/IPv6
  special-purpose, IPv4-mapped/translated, NAT64, 6to4, Teredo, ULA/link-local/site-local/
  multicast blocked). Even with `allow_private=true`, metadata/link-local/special-range addresses
  (`169.254.169.254`, `100.100.100.200`, `fd00:ec2::254`, CGNAT, multicast/reserved, mapped/NAT64
  metadata) and hostnames `metadata*`/`instance-data` stay blocked, and DNS answers are still
  validated. Retries are non-blocking (`delay` inside a coroutine, deferred `nextAttemptAt`
  outside); transient `WebhookDnsResolutionException` is retryable.
- **TLS/storage:** PostgreSQL/MySQL default to `verify-full` for remote hosts and `disable` for
  loopback/Unix sockets (`sslmode=disable`/`allowInsecure=true` are explicit dev opt-outs);
  Redis/MongoDB enable verified TLS for remote hosts by default (`tls: false` dev opt-out);
  Qdrant/Manticore/S3 require HTTPS by default (`allowInsecureHttp: true` explicit dev opt-in).
- **Logs/caches:** `LineFormatter` escapes CR/LF and control characters; `ConfigCache` is
  a JSON data cache (`format: 2`, never included/required as PHP, symlink and foreign/group-readable
  files rejected, old PHP caches ignored/rebuild), `ReflectionCache` and the OpenAPI cache use
  `0700`/`0600` (no unsafe `unserialize`/PHP execution for reflection/OpenAPI). Owner verification
  in `ConfigCache` requires `ext-posix` (`posix_geteuid()`): without it the cache fails closed
  (`store()`/`compile()`/`load()` throw `ConfigException`, `isFresh()` returns `false`,
  `loadIfFresh()` returns `null`). The explicit unsafe dev opt-in
  `ConfigCache::allowInsecureMissingPosixFallback(true)` falls back to `getmyuid()` plus POSIX mode
  bits from `lstat()` (weaker; not recommended in production).
- **Swagger UI:** pinned to `swagger-ui-dist@5.36.0` with SRI (`integrity` +
  `crossorigin="anonymous"`).
- **QUIC:** see [Russian QUIC guide](../guides/quic.md); the TLS client verifies certificates by
  default (system trust store, mandatory `serverName`, opt-out only via explicit `insecure: true`);
  `QuicServer` defaults to `requireRetry=true`,
  per-IP rate limit (100 pps/burst 200), `maxConnections=1024`, `maxConnectionsPerPeer=8`,
  `maxIdleTimeout=30s`, callbacks
  after validation; server connections start `addressValidated=false` with 3× anti-amplification,
  frame-level enforcement, incoming stream limits (`initial_max_streams_*`), enforced idle
  timeout/PTO limit, coalesced datagrams/PN>2³², HTTP/3 callbacks after ready (authenticated 0-RTT
  streams accepted via `QuicConnection::isEarlyDataAuthenticated()`, pre-auth Initial/Handshake
  rejected); revocation/AIA fetcher allows global unicast only via the shared
  `Renesans\NetworkPolicy\IpAddressPolicy` (all A/AAAA validated, IP pinning; IPv4-mapped/
  translated, NAT64, 6to4, Teredo, ULA/link-local/site-local/multicast and special IPv4 ranges
  rejected) with SAN-only hostname validation; use `ServerTicketStore::forMultiWorker()`/
  `requireSharedReplayCache: true` for multi-worker 0-RTT.

## Security review

An internal security review closed **21/21** findings with regression tests; final residual items
N-03..N-07 were closed in sec-residual: the shared `renesans/network-policy` SSRF blocklist used
by QUIC/OIDC/webhooks, mandatory `AddressFilteringHttpClientInterface` for custom OIDC clients,
policy-aware discovery caches (`PolicyAwareDiscoveryCacheInterface`/`getForPolicy()`, safe default
`get()`, poisoned records deleted), fail-closed `ConfigCache` without `ext-posix` (with explicit
unsafe opt-in), QUIC `FetchUrlPolicy` IPv6/IPv4 special-purpose hardening, and password-reset/
email-verification timing alignment. R-01 (re-wrapping the OIDC transport never widens its policy;
`allowInsecureHttp` can only become stricter) and N-06 (all test dependencies of `renesans/security`
are declared in `require-dev`, so its tests resolve standalone) were also closed. This is not a
guarantee that no other
vulnerabilities exist; report issues privately via [`SECURITY.md`](https://github.com/ivlev-dev/renesans/blob/main/SECURITY.md).

## Limitations

- There is no HTML login UI or template engine (API-only); skeleton is a JSON reference API.
- API keys/JWT are bearer credentials — use HTTPS and short TTLs; default JWT validation requires
  `exp`.
- PKCE `plain` is disabled by default; enable only for legacy clients that cannot use `S256`.
- In-memory stores are per process; use Redis/SQL stores for multiple workers/instances.
- Rate limit/cookie/session state in files is node-local; shared storage is required for scaling.
- `SecurityHeadersMiddleware` does not terminate TLS, redirect HTTP→HTTPS or sanitize inputs.
- Fuzz/conformance tests cover parsers (cookie, URI, CBOR/COSE, base64url, Forwarded, CSP,
  Permissions-Policy, OAuth2 forms/PKCE/JWT/JWKS), but they are not a substitute for a security audit.
- Remember-me reuse detection requires the `auth_remember_token_consumed` table; run
  `AuthSchema::upgrade($connection)`/migrations for existing databases (also adds `dpop_jkt`, `jwks`,
  `require_pushed_authorization_requests`, `email`, `validator_hash` and unique indexes; before
  migration affected stores fail closed). TOTP secrets encrypted without callbacks cannot be decrypted — provide
  stable `APP_KEY`-derived callbacks in production.
- QUIC 0-RTT replay cache defaults to in-memory (single worker); multi-worker deployments must use
  `ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache: true` with a shared backend.

See also: [Russian auth guide](../guides/auth.md), [2FA/WebAuthn](../guides/two-factor-webauthn.md),
[OAuth2/OIDC](../guides/oauth2-oidc.md), [Security headers/CSP](../guides/security.md),
[API reference](../reference/api/index.md).
