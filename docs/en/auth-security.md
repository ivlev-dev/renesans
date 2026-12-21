# Authentication and security

Renesans provides a complete API auth stack: password hashing, session/cookie/CSRF protection,
JWT, API tokens, Gate/policies, 2FA (TOTP/HOTP), WebAuthn/passkeys, OAuth2 server/client, OIDC,
rate limiting, security headers/CSP and trusted proxy/IP resolution. Production tokens/state can be
stored in Redis or SQL via `renesans/auth-storage`.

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
`requireExpiration: false` in `JwtOptions`/`JwtValidationOptions`. `JwtGuard::issueToken()` with
`ttl = 0`/`null` creates a token without `exp`, which default validation rejects — prefer short
positive TTLs. `JwtGuard` is stateless: `login()`/`logout()` throw `AuthenticationException`.

### Sessions, cookies, CSRF

`SessionMiddleware` + `SessionManager` (`InMemorySessionStore`, `FileSessionStore`,
`RedisSessionStore`) maintain sessions with TTL/idle/absolute timeouts, flash data and CSRF token.
`CookieJar`/`CookieMiddleware`/`CookieSigner` manage signed cookies; defaults are `HttpOnly`,
`SameSite=Lax`, `Secure` in production. `CsrfMiddleware` requires `X-CSRF-Token` or form `_token`
for unsafe methods (`POST`/`PUT`/`PATCH`/`DELETE`) and returns JSON `403` on failure. Rotate the
session/CSRF token after login/2FA/passkey authentication.

### API tokens

`ApiTokenManager` issues `<prefix><selector>.<secret>` tokens (default prefix `rnsp_`), stores only
selector and `sha256(plain)`. `ApiTokenGuard` accepts `Authorization: Bearer rnsp_...` or
`X-API-Key: rnsp_...`; `AuthContext` guard is `api`. Token permissions intersect with user
permissions in `Gate`/`RequireAbilityMiddleware`. An empty permission list means no abilities (not
wildcard). Stores: `InMemoryApiTokenStore`, `RedisApiTokenStore`, `DatabaseApiTokenStore`; tokens
are revoked, not physically deleted.

### 2FA, passkeys, OAuth2/OIDC

- `TwoFactorLoginService` and `PasskeyLoginService` integrate TOTP/HOTP 2FA and WebAuthn/passkeys
  with `AuthManager` (challenge TTL/attempt limits, session rotation, clone detection via
  `signCount`). Distributed stores: Redis/SQL (`renesans/auth-storage`).
- OAuth2 server: `authorization_code` with **mandatory PKCE for public clients**, **`S256` allowed
  by default; `plain` is rejected unless `allowPlainPkce: true`**; refresh token rotation with reuse
  detection; client credentials; revocation/introspection; optional JWT access tokens; discovery.
- OAuth2 client: authorization code + PKCE (S256 challenge), refresh, client credentials, PAR,
  device grant, DPoP/JAR/JARM helpers.
- OIDC: relying party (discovery, code + PKCE/state/nonce, ID token JWKS validation, UserInfo,
  refresh, end session) and provider (`OidcProvider`, discovery, JWKS, UserInfo, ID token).

### Rate limiting

`RateLimitMiddleware` with `FixedWindow`, `SlidingWindow`, `TokenBucket`; stores
`InMemoryRateLimitStore`, `RedisRateLimitStore` (atomic Lua), `DatabaseRateLimitStore`
(`auth-storage`); returns `429` with `Retry-After` and `RateLimit-*` headers. Key resolvers include
`ClientIpRateLimitKeyResolver` (with trusted proxies), `UserOrIpKeyResolver`, `CallableKeyResolver`.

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

See also: [Russian auth guide](../guides/auth.md), [2FA/WebAuthn](../guides/two-factor-webauthn.md),
[OAuth2/OIDC](../guides/oauth2-oidc.md), [Security headers/CSP](../guides/security.md),
[API reference](../reference/api/index.md).
