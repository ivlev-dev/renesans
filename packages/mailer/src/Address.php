<?php

declare(strict_types=1);

namespace Renesans\Mailer;

use Renesans\Mailer\Exception\InvalidAddressException;
use Renesans\Mailer\Internal\HeaderEncoder;

final readonly class Address
{
    public string $email;

    public ?string $name;

    public function __construct(string $email, ?string $name = null)
    {
        if (preg_match('/[\x00-\x1F\x7F<>,]/', $email) === 1) {
            throw new InvalidAddressException('Email address contains forbidden characters');
        }

        $trimmedEmail = trim($email);

        if ($trimmedEmail === '' || str_contains($trimmedEmail, ' ')) {
            throw new InvalidAddressException('Email address contains forbidden characters');
        }

        if (filter_var($trimmedEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidAddressException('Invalid email address: ' . $trimmedEmail);
        }

        $atPosition = strrpos($trimmedEmail, '@');

        if ($atPosition === false) {
            throw new InvalidAddressException('Invalid email address: ' . $trimmedEmail);
        }

        $local = substr($trimmedEmail, 0, $atPosition);
        $domain = strtolower(substr($trimmedEmail, $atPosition + 1));

        if ($local === '' || $domain === '') {
            throw new InvalidAddressException('Invalid email address: ' . $trimmedEmail);
        }

        $normalizedEmail = $local . '@' . $domain;

        if ($name !== null) {
            if (preg_match('/[\x00-\x1F\x7F,<>]/', $name) === 1) {
                throw new InvalidAddressException('Display name contains forbidden characters');
            }

            $name = trim($name);

            if ($name === '') {
                $name = null;
            }
        }

        $this->email = $normalizedEmail;
        $this->name = $name;
    }

    public static function fromString(string $address): self
    {
        $address = trim($address);

        if ($address === '' || str_contains($address, "\r") || str_contains($address, "\n")) {
            throw new InvalidAddressException('Invalid address string');
        }

        if (preg_match('/^(.*?)<([^<>]+)>$/s', $address, $matches) === 1) {
            $name = trim($matches[1]);
            $email = trim($matches[2]);

            if (str_starts_with($name, '"') && str_ends_with($name, '"') && strlen($name) >= 2) {
                $name = substr($name, 1, -1);
                $name = str_replace(['\\"', '\\\\'], ['"', '\\'], $name);
            }

            return new self($email, $name === '' ? null : $name);
        }

        return new self($address);
    }

    public function format(): string
    {
        if ($this->name === null) {
            return $this->email;
        }

        return HeaderEncoder::encodeDisplayName($this->name) . ' <' . $this->email . '>';
    }

    public function toString(): string
    {
        return $this->format();
    }

    public function __toString(): string
    {
        return $this->format();
    }

    public function equals(self $other): bool
    {
        return strcasecmp($this->email, $other->email) === 0 && $this->name === $other->name;
    }
}
