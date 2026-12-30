<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

final class ClientSecretHasher
{
    private const int CACHE_LIMIT = 256;

    /**
     * @var array<string, string>
     */
    private static array $verified = [];

    public static function hash(#[\SensitiveParameter] string $secret): string
    {
        $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $options = $algorithm === PASSWORD_ARGON2ID
            ? ['memory_cost' => 32768, 'time_cost' => 3, 'threads' => 1]
            : ['cost' => 11];
        return password_hash($secret, $algorithm, $options);
    }

    public static function verify(string $hash, #[\SensitiveParameter] string $secret): bool
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $hash) === 1) {
            return hash_equals($hash, hash('sha256', $secret));
        }

        $digest = self::$verified[$hash] ?? null;

        if ($digest !== null && hash_equals($digest, hash('sha256', $secret))) {
            return true;
        }

        if (!password_verify($secret, $hash)) {
            return false;
        }

        if (count(self::$verified) >= self::CACHE_LIMIT && !isset(self::$verified[$hash])) {
            self::$verified = array_slice(self::$verified, 1, null, true);
        }

        self::$verified[$hash] = hash('sha256', $secret);

        return true;
    }
}
