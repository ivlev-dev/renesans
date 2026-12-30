<?php

declare(strict_types=1);

namespace Renesans\Password;

use InvalidArgumentException;

final readonly class PasswordPolicy
{
    public const int BCRYPT_MAX_BYTES = 72;

    private const string DIGITS = '0123456789';
    private const string UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const string LOWER = 'abcdefghijklmnopqrstuvwxyz';
    private const string WHITESPACE = "\x09\x0A\x0B\x0C\x0D\x20";

    private readonly bool $hasMbstring;

    private readonly string $asciiCheck;

    private readonly string $unicodeCheck;

    public function __construct(
        public int $minLength = 8,
        public ?int $maxLength = 128,
        public ?int $maxBytes = null,
        public bool $requireUppercase = true,
        public bool $requireLowercase = true,
        public bool $requireDigit = true,
        public bool $requireSymbol = false,
        public bool $forbidWhitespace = false,
    ) {
        if ($this->minLength < 0) {
            throw new InvalidArgumentException('Minimum password length must not be negative.');
        }

        if ($this->maxLength !== null && $this->maxLength < $this->minLength) {
            throw new InvalidArgumentException('Maximum password length must be greater than or equal to minimum length.');
        }

        if ($this->maxBytes !== null && $this->maxBytes < 1) {
            throw new InvalidArgumentException('Maximum password byte length must be positive.');
        }

        $this->hasMbstring = \function_exists('mb_strlen');
        $ascii = '';
        $unicode = '';

        if ($this->requireUppercase) {
            $ascii .= '(?=.*[A-Z])';
            $unicode .= '(?=.*\p{Lu})';
        }

        if ($this->requireLowercase) {
            $ascii .= '(?=.*[a-z])';
            $unicode .= '(?=.*\p{Ll})';
        }

        if ($this->requireDigit) {
            $ascii .= '(?=.*[0-9])';
            $unicode .= '(?=.*\p{Nd})';
        }

        if ($this->requireSymbol) {
            $ascii .= '(?=.*[^A-Za-z0-9\s])';
            $unicode .= '(?=.*[^\p{L}\p{N}\s])';
        }

        if ($this->forbidWhitespace) {
            $ascii .= '(?!.*\s)';
            $unicode .= '(?!.*\s)';
        }

        if ($ascii === '') {
            $this->asciiCheck = '';
            $this->unicodeCheck = '';
        } else {
            $this->asciiCheck = '/\A' . $ascii . '[\x00-\x7F]*\z/s';
            $this->unicodeCheck = '/\A' . $unicode . '.*\z/su';
        }
    }

    public static function defaults(): self
    {
        return new self();
    }

    public static function bcryptCompatible(): self
    {
        return new self(maxBytes: self::BCRYPT_MAX_BYTES);
    }

    public static function fromHasherOptions(PasswordHasherOptions $options): self
    {
        if ($options->algorithm === PasswordAlgorithm::Bcrypt) {
            return new self(maxBytes: self::BCRYPT_MAX_BYTES);
        }

        return new self();
    }

    public static function forHasher(PasswordHasher $hasher): self
    {
        return self::fromHasherOptions($hasher->options());
    }

    public function validate(string $password): PasswordPolicyResult
    {
        $errors = [];
        $asciiPassed = false;

        if ($this->asciiCheck === '') {
            $isAscii = preg_match('/[^\x00-\x7F]/', $password) !== 1;
            $length = $isAscii
                ? strlen($password)
                : ($this->hasMbstring ? \mb_strlen($password, 'UTF-8') : strlen($password));
        } elseif (preg_match($this->asciiCheck, $password) === 1) {
            $asciiPassed = true;
            $isAscii = true;
            $length = strlen($password);
        } else {
            $isAscii = preg_match('/[^\x00-\x7F]/', $password) !== 1;
            $length = $isAscii
                ? strlen($password)
                : ($this->hasMbstring ? \mb_strlen($password, 'UTF-8') : strlen($password));
        }

        if ($length < $this->minLength) {
            $errors[] = sprintf('Password must be at least %d characters long.', $this->minLength);
        }

        if ($this->maxLength !== null && $length > $this->maxLength) {
            $errors[] = sprintf('Password must be at most %d characters long.', $this->maxLength);
        }

        if ($this->maxBytes !== null && strlen($password) > $this->maxBytes) {
            $errors[] = sprintf('Password must be at most %d bytes long.', $this->maxBytes);
        }

        if ($isAscii) {
            if (!$asciiPassed && $this->asciiCheck !== '') {
                $this->collectAsciiErrors($password, $errors);
            }
        } elseif ($this->unicodeCheck !== '' && preg_match($this->unicodeCheck, $password) !== 1) {
            $this->collectUnicodeErrors($password, $errors);
        }

        return new PasswordPolicyResult($errors);
    }

    public function assertValid(string $password): void
    {
        $result = $this->validate($password);

        if (!$result->isValid()) {
            throw new PasswordPolicyException($result);
        }
    }

    /**
     * @param list<string> $errors
     */
    private function collectAsciiErrors(string $password, array &$errors): void
    {
        if ($this->requireUppercase && strpbrk($password, self::UPPER) === false) {
            $errors[] = 'Password must contain at least one uppercase letter.';
        }

        if ($this->requireLowercase && strpbrk($password, self::LOWER) === false) {
            $errors[] = 'Password must contain at least one lowercase letter.';
        }

        if ($this->requireDigit && strpbrk($password, self::DIGITS) === false) {
            $errors[] = 'Password must contain at least one digit.';
        }

        if ($this->requireSymbol && preg_match('/[^A-Za-z0-9\s]/', $password) !== 1) {
            $errors[] = 'Password must contain at least one symbol.';
        }

        if ($this->forbidWhitespace && strpbrk($password, self::WHITESPACE) !== false) {
            $errors[] = 'Password must not contain whitespace.';
        }
    }

    /**
     * @param list<string> $errors
     */
    private function collectUnicodeErrors(string $password, array &$errors): void
    {
        if ($this->requireUppercase && preg_match('/\p{Lu}/u', $password) !== 1) {
            $errors[] = 'Password must contain at least one uppercase letter.';
        }

        if ($this->requireLowercase && preg_match('/\p{Ll}/u', $password) !== 1) {
            $errors[] = 'Password must contain at least one lowercase letter.';
        }

        if ($this->requireDigit && preg_match('/\p{Nd}/u', $password) !== 1) {
            $errors[] = 'Password must contain at least one digit.';
        }

        if ($this->requireSymbol && preg_match('/[^\p{L}\p{N}\s]/u', $password) !== 1) {
            $errors[] = 'Password must contain at least one symbol.';
        }

        if ($this->forbidWhitespace && preg_match('/\s/u', $password) === 1) {
            $errors[] = 'Password must not contain whitespace.';
        }
    }
}
