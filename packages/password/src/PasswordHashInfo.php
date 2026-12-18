<?php

declare(strict_types=1);

namespace Renesans\Password;

final readonly class PasswordHashInfo
{
    private const string DIGITS = '0123456789';
    private const string BASE64_URL = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
    private const string BCRYPT_REST = './ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    /**
     * @param array<string, int> $options
     */
    public function __construct(
        public PasswordAlgorithm $algorithm,
        public string $prefix,
        public array $options = [],
    ) {
    }

    public static function tryFromHash(string $hash): ?self
    {
        if (str_starts_with($hash, '$argon2id$v=')) {
            return self::tryFromArgonHash($hash, 12, PasswordAlgorithm::Argon2id);
        }

        if (str_starts_with($hash, '$argon2i$v=')) {
            return self::tryFromArgonHash($hash, 11, PasswordAlgorithm::Argon2i);
        }

        return self::tryFromBcryptHash($hash);
    }

    public function memoryCost(): ?int
    {
        return $this->options['memory_cost'] ?? null;
    }

    public function timeCost(): ?int
    {
        return $this->options['time_cost'] ?? null;
    }

    public function threads(): ?int
    {
        return $this->options['threads'] ?? null;
    }

    public function bcryptCost(): ?int
    {
        return $this->options['cost'] ?? null;
    }

    private static function tryFromArgonHash(string $hash, int $offset, PasswordAlgorithm $algorithm): ?self
    {
        $parts = explode('$', substr($hash, $offset));

        if (count($parts) !== 4) {
            return null;
        }

        [$version, $parameters, $salt, $digest] = $parts;

        if ($version === '' || strspn($version, self::DIGITS) !== strlen($version)) {
            return null;
        }

        $costs = explode(',', $parameters);

        if (count($costs) !== 3) {
            return null;
        }

        $memoryRaw = self::parseCost($costs[0], 'm=');
        $timeRaw = self::parseCost($costs[1], 't=');
        $threadsRaw = self::parseCost($costs[2], 'p=');

        if ($memoryRaw === null || $timeRaw === null || $threadsRaw === null) {
            return null;
        }

        $memoryCost = (int) $memoryRaw;
        $timeCost = (int) $timeRaw;
        $threads = (int) $threadsRaw;

        if ($memoryCost < PasswordHasherOptions::MIN_MEMORY_COST
            || $timeCost < PasswordHasherOptions::MIN_TIME_COST
            || $threads < PasswordHasherOptions::MIN_THREADS
        ) {
            return null;
        }

        if (!self::isBase64UrlPart($salt) || !self::isBase64UrlPart($digest)) {
            return null;
        }

        $decodedSalt = base64_decode($salt, true);
        $decodedDigest = base64_decode($digest, true);

        if ($decodedSalt === false || $decodedDigest === false
            || strlen($decodedSalt) < 8 || strlen($decodedDigest) < 16
        ) {
            return null;
        }

        return new self(
            algorithm: $algorithm,
            prefix: $algorithm->hashPrefix(),
            options: [
                'memory_cost' => $memoryCost,
                'time_cost' => $timeCost,
                'threads' => $threads,
            ],
        );
    }

    private static function tryFromBcryptHash(string $hash): ?self
    {
        if (strlen($hash) !== 60) {
            return null;
        }

        $variant = $hash[2] ?? '';

        if ($hash[0] !== '$' || $hash[1] !== '2' || ($variant !== 'a' && $variant !== 'b' && $variant !== 'y')
            || $hash[3] !== '$' || $hash[6] !== '$'
        ) {
            return null;
        }

        $costRaw = substr($hash, 4, 2);

        if (strspn($costRaw, self::DIGITS) !== 2) {
            return null;
        }

        if (strspn(substr($hash, 7), self::BCRYPT_REST) !== 53) {
            return null;
        }

        $cost = (int) $costRaw;

        if ($cost < PasswordHasherOptions::MIN_BCRYPT_COST || $cost > PasswordHasherOptions::MAX_BCRYPT_COST) {
            return null;
        }

        return new self(
            algorithm: PasswordAlgorithm::Bcrypt,
            prefix: '$2' . $variant . '$',
            options: ['cost' => $cost],
        );
    }

    private static function parseCost(string $value, string $prefix): ?string
    {
        $length = strlen($prefix);

        if (!str_starts_with($value, $prefix)) {
            return null;
        }

        $digits = substr($value, $length);

        if ($digits === '' || strspn($digits, self::DIGITS) !== strlen($digits)) {
            return null;
        }

        return $digits;
    }

    private static function isBase64UrlPart(string $value): bool
    {
        return $value !== '' && strspn($value, self::BASE64_URL) === strlen($value);
    }
}
