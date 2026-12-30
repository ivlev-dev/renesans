<?php

declare(strict_types=1);

use App\Http\Middleware\RateLimitExceededHandler;

$appName = $env?->get('APP_NAME', 'Renesans Skeleton') ?? 'Renesans Skeleton';
$appUrl = rtrim($env?->get('APP_URL', 'http://localhost:8080') ?? 'http://localhost:8080', '/');
$appEnv = $env?->get('APP_ENV', 'production') ?? 'production';
$secureDefault = $appEnv === 'production';
$secureRaw = $env?->get('SESSION_SECURE');
$secure = $secureRaw === null || trim($secureRaw) === ''
    ? $secureDefault
    : ($env?->bool('SESSION_SECURE', $secureDefault) ?? $secureDefault);

$webAuthnOrigin = $env?->get('WEBAUTHN_ORIGIN');
$allowedOrigins = $webAuthnOrigin !== null && trim($webAuthnOrigin) !== ''
    ? array_values(array_filter(array_map('trim', explode(',', $webAuthnOrigin)), static fn (string $origin): bool => $origin !== ''))
    : [$appUrl];
$rateLimitStoreRaw = $env?->get('RATE_LIMIT_STORE');
$rateLimitStore = $rateLimitStoreRaw !== null && trim($rateLimitStoreRaw) !== ''
    ? strtolower(trim($rateLimitStoreRaw))
    : ($appEnv === 'production' ? 'database' : 'memory');
$rateLimitStoreConfig = match ($rateLimitStore) {
    'database', 'sql', 'db' => [
        'driver' => 'database',
        'id' => \Renesans\AuthStorage\RateLimit\DatabaseRateLimitStore::class,
    ],
    'redis' => [
        'driver' => 'redis',
        'connection' => [
            'host' => $env?->get('REDIS_HOST', '127.0.0.1') ?? '127.0.0.1',
            'port' => $env?->int('REDIS_PORT', 6379) ?? 6379,
            'password' => $env?->get('REDIS_PASSWORD', '') ?? '',
            'database' => $env?->int('REDIS_DB', 0) ?? 0,
        ],
    ],
    default => $rateLimitStore,
};

return [
    'table_prefix' => 'app_',
    'password' => [
        'argon2_memory' => $env?->int('AUTH_ARGON2_MEMORY', 65536) ?? 65536,
        'argon2_time' => $env?->int('AUTH_ARGON2_TIME', 4) ?? 4,
        'argon2_threads' => $env?->int('AUTH_ARGON2_THREADS', 2) ?? 2,
        'policy' => [
            'min_length' => $env?->int('AUTH_PASSWORD_MIN_LENGTH', 8) ?? 8,
            'max_length' => $env?->int('AUTH_PASSWORD_MAX_LENGTH', 128) ?? 128,
            'require_uppercase' => $env?->bool('AUTH_PASSWORD_REQUIRE_UPPERCASE', true) ?? true,
            'require_lowercase' => $env?->bool('AUTH_PASSWORD_REQUIRE_LOWERCASE', true) ?? true,
            'require_digit' => $env?->bool('AUTH_PASSWORD_REQUIRE_DIGIT', true) ?? true,
            'require_symbol' => $env?->bool('AUTH_PASSWORD_REQUIRE_SYMBOL', false) ?? false,
            'forbid_whitespace' => $env?->bool('AUTH_PASSWORD_FORBID_WHITESPACE', false) ?? false,
        ],
    ],
    'session_key' => 'auth.user_id',
    'remember' => [
        'cookie_name' => $env?->get('AUTH_REMEMBER_COOKIE', 'renesans_remember') ?? 'renesans_remember',
        'lifetime' => $env?->int('AUTH_REMEMBER_LIFETIME', 2592000) ?? 2592000,
        'secure' => $secure,
        'http_only' => true,
        'same_site' => 'lax',
        'path' => '/',
    ],
    'api_tokens' => [
        'prefix' => $env?->get('AUTH_API_TOKEN_PREFIX', 'rnsp_') ?? 'rnsp_',
        'default_ttl' => $env?->int('AUTH_API_TOKEN_TTL', 2592000) ?? 2592000,
    ],
    'password_reset' => [
        'ttl' => $env?->int('AUTH_PASSWORD_RESET_TTL', 3600) ?? 3600,
        'token_bytes' => 32,
    ],
    'email_verification' => [
        'ttl' => $env?->int('AUTH_EMAIL_VERIFICATION_TTL', 86400) ?? 86400,
        'token_bytes' => 32,
    ],
    'two_factor' => [
        'issuer' => $env?->get('AUTH_TWO_FACTOR_ISSUER', $appName) ?? $appName,
        'digits' => 6,
        'period' => 30,
        'window' => $env?->int('AUTH_TWO_FACTOR_WINDOW', 1) ?? 1,
        'recovery_count' => 10,
        'recovery_length' => 10,
        'recovery_segments' => 2,
        'challenge_ttl' => 300,
        'max_attempts' => 5,
        'secret_bytes' => 20,
    ],
    'webauthn' => [
        'rp_id' => $env?->get('WEBAUTHN_RP_ID', 'localhost') ?? 'localhost',
        'rp_name' => $env?->get('WEBAUTHN_RP_NAME', $appName) ?? $appName,
        'allowed_origins' => $allowedOrigins,
        'timeout' => 60000,
        'challenge_bytes' => 32,
        'attestation' => 'none',
        'user_verification' => $env?->get('WEBAUTHN_USER_VERIFICATION', 'required') ?? 'required',
        'resident_key' => 'preferred',
    ],
    'rate_limits' => [
        'store' => $rateLimitStoreConfig,
        'trusted_proxies' => [],
        'on_exceeded' => RateLimitExceededHandler::class,
        'rules' => [
            ['method' => 'POST', 'path' => '/auth/login', 'key' => 'auth-login', 'max_attempts' => 5, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/register', 'key' => 'auth-register', 'max_attempts' => 5, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/forgot-password', 'key' => 'auth-forgot-password', 'max_attempts' => 5, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/reset-password', 'key' => 'auth-reset-password', 'max_attempts' => 5, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/verify-email', 'key' => 'auth-verify-email', 'max_attempts' => 5, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/two-factor/verify', 'key' => 'auth-two-factor-verify', 'max_attempts' => 10, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/2fa/enroll', 'key' => 'auth-two-factor-enroll', 'max_attempts' => 10, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/2fa/confirm', 'key' => 'auth-two-factor-confirm', 'max_attempts' => 10, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/2fa/disable', 'key' => 'auth-two-factor-disable', 'max_attempts' => 10, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/passkeys/register/options', 'key' => 'auth-passkey-register-options', 'max_attempts' => 10, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/passkeys/register/verify', 'key' => 'auth-passkey-register-verify', 'max_attempts' => 10, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/passkeys/login/options', 'key' => 'auth-passkey-login-options', 'max_attempts' => 10, 'decay_seconds' => 60],
            ['method' => 'POST', 'path' => '/auth/passkeys/login/verify', 'key' => 'auth-passkey-login-verify', 'max_attempts' => 10, 'decay_seconds' => 60],
        ],
    ],
];
