<?php

declare(strict_types=1);

namespace Renesans\Password;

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
        $constant = $this->constantName();
        if (!defined($constant)) {
            return false;
        }

        return in_array($this->hashPrefix(), password_algos(), true);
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
