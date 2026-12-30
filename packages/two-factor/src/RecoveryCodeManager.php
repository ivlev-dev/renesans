<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;
use Renesans\Password\PasswordHasher;

final class RecoveryCodeManager
{
    private const string NORMALIZE_CHARS = " \t\n\r\v\f-";

    private const array NORMALIZE_MAP = [
        ' ' => '',
        "\t" => '',
        "\n" => '',
        "\r" => '',
        "\v" => '',
        "\f" => '',
        '-' => '',
    ];

    private const string HASH_PREFIX = 'r1$';

    private readonly ?string $pepper;

    public function __construct(
        private readonly PasswordHasher $hasher,
        private readonly RecoveryCodeOptions $options = new RecoveryCodeOptions(),
        ?string $pepper = null,
    ) {
        $this->pepper = $pepper ?? $options->pepper;

        if ($this->pepper !== null && trim($this->pepper) === '') {
            throw new InvalidArgumentException('Recovery code pepper must not be empty.');
        }
    }

    public function options(): RecoveryCodeOptions
    {
        return $this->options;
    }

    public function generate(?int $count = null): RecoveryCodesResult
    {
        $total = $count ?? $this->options->count;

        if ($total < 1 || $total > 100) {
            throw new InvalidArgumentException('Recovery code count must be between 1 and 100.');
        }

        $alphabet = RecoveryCodeOptions::ALPHABET;
        $maxIndex = strlen($alphabet) - 1;
        $chunkLength = max(1, intdiv($this->options->length, $this->options->segments));
        $plainCodes = [];
        $hashedCodes = [];

        for ($i = 0; $i < $total; $i++) {
            $characters = '';

            for ($j = 0; $j < $this->options->length; $j++) {
                $characters .= $alphabet[random_int(0, $maxIndex)];
            }

            $plain = implode('-', str_split($characters, $chunkLength));
            $plainCodes[] = $plain;
            $hashedCodes[] = $this->hashCode($characters);
        }

        return new RecoveryCodesResult($plainCodes, $hashedCodes);
    }

    public function normalize(string $code): string
    {
        if (strpbrk($code, self::NORMALIZE_CHARS) !== false) {
            $code = strtr($code, self::NORMALIZE_MAP);
        }

        return strtoupper($code);
    }

    /**
     * @param list<string> $hashedCodes
     */
    public function verify(string $code, array $hashedCodes): ?int
    {
        $normalized = $this->normalize($code);

        if ($normalized === '' || $hashedCodes === []) {
            return null;
        }

        foreach ($hashedCodes as $index => $hash) {
            if ($this->verifyHash($normalized, $hash)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param list<string> $hashedCodes
     * @return list<string>|null
     */
    public function verifyAndConsume(string $code, array $hashedCodes, ?int &$index = null): ?array
    {
        $index = null;
        $matchedIndex = $this->verify($code, $hashedCodes);

        if ($matchedIndex === null) {
            return null;
        }

        $index = $matchedIndex;
        $remaining = $hashedCodes;
        array_splice($remaining, $matchedIndex, 1);

        return $remaining;
    }

    private function hashCode(string $normalized): string
    {
        $salt = random_bytes(16);

        return self::HASH_PREFIX . bin2hex($salt) . '$' . $this->digest($normalized, $salt);
    }

    private function verifyHash(string $normalized, string $hash): bool
    {
        if (str_starts_with($hash, self::HASH_PREFIX)) {
            $parts = explode('$', $hash, 3);

            if (count($parts) !== 3 || strlen($parts[1]) !== 32) {
                return false;
            }

            $salt = hex2bin($parts[1]);

            if ($salt === false) {
                return false;
            }

            return hash_equals($this->digest($normalized, $salt), $parts[2]);
        }

        return $this->hasher->verify($normalized, $hash);
    }

    private function digest(string $normalized, string $salt): string
    {
        return hash_hmac('sha256', $salt . ':' . $normalized, $this->pepper ?? 'renesans-recovery-code-v1');
    }
}
