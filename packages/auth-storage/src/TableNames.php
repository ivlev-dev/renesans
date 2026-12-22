<?php

declare(strict_types=1);

namespace Renesans\AuthStorage;

use InvalidArgumentException;

final class TableNames
{
    public const string CLIENTS = 'oauth2_clients';

    public const string AUTHORIZATION_CODES = 'oauth2_authorization_codes';

    public const string ACCESS_TOKENS = 'oauth2_access_tokens';

    public const string REFRESH_TOKENS = 'oauth2_refresh_tokens';

    public const string WEBAUTHN_CREDENTIALS = 'webauthn_credentials';

    public const string WEBAUTHN_CHALLENGES = 'webauthn_challenges';

    public const string TWO_FACTOR_USERS = 'two_factor_users';

    public const string TWO_FACTOR_RECOVERY_CODES = 'two_factor_recovery_codes';

    public const string TWO_FACTOR_TIME_STEPS = 'two_factor_time_steps';

    public const string TWO_FACTOR_TIME_STEP_STATE = 'two_factor_time_step_state';

    public const string REMEMBER_TOKENS = 'auth_remember_tokens';

    public const string REMEMBER_TOKEN_CONSUMED = 'auth_remember_token_consumed';

    public const string API_TOKENS = 'auth_api_tokens';

    public const string PASSWORD_RESET_TOKENS = 'auth_password_reset_tokens';

    public const string EMAIL_VERIFICATION_TOKENS = 'auth_email_verification_tokens';

    public const string OAUTH2_CLIENT_STATES = 'oauth2_client_states';

    public const string OAUTH2_CLIENT_TOKENS = 'oauth2_client_tokens';

    public const string OIDC_CLIENT_STATES = 'oidc_client_states';

    public const string OIDC_DISCOVERY_CACHE = 'oidc_discovery_cache';

    public const string OIDC_JWKS_CACHE = 'oidc_jwks_cache';

    public const string RATE_LIMIT_BUCKETS = 'rate_limit_buckets';

    /**
     * @var list<string>
     */
    public const array ALL = [
        self::CLIENTS,
        self::AUTHORIZATION_CODES,
        self::ACCESS_TOKENS,
        self::REFRESH_TOKENS,
        self::WEBAUTHN_CREDENTIALS,
        self::WEBAUTHN_CHALLENGES,
        self::TWO_FACTOR_USERS,
        self::TWO_FACTOR_RECOVERY_CODES,
        self::TWO_FACTOR_TIME_STEPS,
        self::TWO_FACTOR_TIME_STEP_STATE,
        self::REMEMBER_TOKENS,
        self::REMEMBER_TOKEN_CONSUMED,
        self::API_TOKENS,
        self::PASSWORD_RESET_TOKENS,
        self::EMAIL_VERIFICATION_TOKENS,
        self::OAUTH2_CLIENT_STATES,
        self::OAUTH2_CLIENT_TOKENS,
        self::OIDC_CLIENT_STATES,
        self::OIDC_DISCOVERY_CACHE,
        self::OIDC_JWKS_CACHE,
        self::RATE_LIMIT_BUCKETS,
    ];

    private const int MAX_PREFIX_LENGTH = 16;

    private function __construct()
    {
    }

    public static function validatePrefix(string $prefix): void
    {
        if ($prefix === '') {
            return;
        }

        if (strlen($prefix) > self::MAX_PREFIX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'Auth storage table prefix must not exceed %d characters.',
                self::MAX_PREFIX_LENGTH,
            ));
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $prefix) !== 1) {
            throw new InvalidArgumentException(
                'Auth storage table prefix must contain only letters, digits and underscores and start with a letter or underscore.',
            );
        }
    }

    public static function table(string $base, string $prefix): string
    {
        self::validatePrefix($prefix);

        if (!in_array($base, self::ALL, true)) {
            throw new InvalidArgumentException(sprintf('Unknown auth storage table "%s".', $base));
        }

        return $prefix . $base;
    }

    /**
     * @return array<string, string>
     */
    public static function all(string $prefix): array
    {
        self::validatePrefix($prefix);
        $tables = [];

        foreach (self::ALL as $base) {
            $tables[$base] = $prefix . $base;
        }

        return $tables;
    }
}
