<?php

declare(strict_types=1);

namespace Renesans\Password;

use ValueError;

final class PasswordHasher
{
    private readonly PasswordHasherOptions $options;

    private readonly string $algorithm;

    /**
     * @var array<string, int>
     */
    private readonly array $hashOptions;

    private ?string $dummyHash = null;

    public function __construct(?PasswordHasherOptions $options = null)
    {
        $this->options = $options ?? new PasswordHasherOptions();
        $this->algorithm = $this->options->algorithm->passwordAlgo();
        $this->hashOptions = $this->options->toPhpOptions();
    }

    public function options(): PasswordHasherOptions
    {
        return $this->options;
    }

    public function hash(string $password): string
    {
        if ($this->options->algorithm === PasswordAlgorithm::Bcrypt && strlen($password) > PasswordPolicy::BCRYPT_MAX_BYTES) {
            throw new PasswordException('Bcrypt passwords must not exceed 72 bytes.');
        }

        try {
            return password_hash(
                $password,
                $this->algorithm,
                $this->hashOptions,
            );
        } catch (ValueError $exception) {
            throw new PasswordException('Unable to hash password: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public function verify(string $password, string $hash): bool
    {
        $info = PasswordHashInfo::tryFromHash($hash);

        if ($info === null) {
            return false;
        }

        return $this->verifyWithInfo($password, $hash, $info);
    }

    public function verifyWithInfo(string $password, string $hash, PasswordHashInfo $info): bool
    {
        return $this->verifyHash($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        $info = PasswordHashInfo::tryFromHash($hash);

        if ($info === null) {
            return true;
        }

        return $this->needsRehashWithInfo($hash, $info);
    }

    public function needsRehashWithInfo(string $hash, PasswordHashInfo $info): bool
    {
        return $this->needsRehashWithInfoInternal($hash, $info);
    }

    public function verifyAndRehash(string $password, string $hash): ?string
    {
        $info = PasswordHashInfo::tryFromHash($hash);

        if ($info === null || !$this->verifyWithInfo($password, $hash, $info)) {
            return null;
        }

        if (!$this->needsRehashWithInfoInternal($hash, $info)) {
            return null;
        }

        return $this->hash($password);
    }

    public function info(string $hash): ?PasswordHashInfo
    {
        return PasswordHashInfo::tryFromHash($hash);
    }

    public function infoOrFail(string $hash): PasswordHashInfo
    {
        $info = $this->info($hash);

        if ($info === null) {
            throw new InvalidPasswordHashException();
        }

        return $info;
    }

    public function algo(string $hash): ?PasswordAlgorithm
    {
        return $this->info($hash)?->algorithm;
    }

    public function precomputeDummyHash(): string
    {
        return $this->dummyHash();
    }

    public function dummyHash(): string
    {
        if ($this->dummyHash === null) {
            $this->dummyHash = $this->hash(bin2hex(random_bytes(32)));
        }

        return $this->dummyHash;
    }

    public function verifyDummy(string $password): bool
    {
        try {
            password_verify($password, $this->dummyHash());
        } catch (ValueError) {
            return false;
        }

        return false;
    }

    private function verifyHash(string $password, string $hash): bool
    {
        try {
            return password_verify($password, $hash);
        } catch (ValueError) {
            return false;
        }
    }

    private function needsRehashWithInfoInternal(string $hash, PasswordHashInfo $info): bool
    {
        if ($this->options->algorithm === PasswordAlgorithm::Bcrypt) {
            return $info->algorithm !== PasswordAlgorithm::Bcrypt
                || $info->bcryptCost() !== $this->options->bcryptCost;
        }

        if ($info->algorithm !== $this->options->algorithm
            || $info->memoryCost() !== $this->options->memoryCost
            || $info->timeCost() !== $this->options->timeCost
            || $info->threads() !== $this->options->threads
        ) {
            return true;
        }

        if ($this->options->hashLength === null) {
            return false;
        }

        try {
            return password_needs_rehash($hash, $this->algorithm, $this->hashOptions);
        } catch (ValueError) {
            return true;
        }
    }
}
