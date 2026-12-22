<?php

declare(strict_types=1);

namespace Renesans\Password;

use ValueError;

enum PasswordAlgorithm: string
{
    case Argon2id = 'argon2id';
    case Argon2i = 'argon2i';
    case Bcrypt = 'bcrypt';

    public static function default(): self
    {
        return self::Argon2id;
    }

    public function hashPrefix(): string
    {
        return match ($this) {
            self::Argon2id => 'argon2id',
            self::Argon2i => 'argon2i',
            self::Bcrypt => '2y',
        };
    }

    public function isAvailable(): bool
    {
        /** @var array<string, bool> $probeResults */
        static $probeResults = [];

        if (isset($probeResults[$this->value])) {
            return $probeResults[$this->value];
        }

        $constant = $this->constantName();
        if (!defined($constant) || !in_array($this->hashPrefix(), password_algos(), true)) {
            return $probeResults[$this->value] = false;
        }

        $algorithm = constant($constant);

        if (!is_string($algorithm) && !is_int($algorithm)) {
            return $probeResults[$this->value] = false;
        }

        $options = $this === self::Bcrypt
            ? ['cost' => 4]
            : ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1];

        try {
            $hash = password_hash('availability-probe', $algorithm, $options);
        } catch (ValueError) {
            return $probeResults[$this->value] = false;
        }

        return $probeResults[$this->value] = str_starts_with($hash, '$' . $this->hashPrefix() . '$');
    }

    public function assertAvailable(): void
    {
        if (!$this->isAvailable()) {
            throw new PasswordException(sprintf(
                'Password algorithm "%s" is not available in this PHP build.',
                $this->value,
            ));
        }
    }

    public function passwordAlgo(): string
    {
        $this->assertAvailable();

        return match ($this) {
            self::Argon2id => PASSWORD_ARGON2ID,
            self::Argon2i => PASSWORD_ARGON2I,
            self::Bcrypt => PASSWORD_BCRYPT,
        };
    }

    private function constantName(): string
    {
        return match ($this) {
            self::Argon2id => 'PASSWORD_ARGON2ID',
            self::Argon2i => 'PASSWORD_ARGON2I',
            self::Bcrypt => 'PASSWORD_BCRYPT',
        };
    }
}
