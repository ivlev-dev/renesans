<?php

declare(strict_types=1);

namespace Renesans\Security;

final readonly class CspNonce
{
    private const string PATTERN = '/^[A-Za-z0-9+\/_-]+={0,2}$/';

    public string $value;

    public function __construct(string $value)
    {
        if ($value === '' || preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidSecurityHeaderException('CSP nonce must be a non-empty base64 value.');
        }

        $this->value = $value;
    }

    public static function generate(): self
    {
        return new self(base64_encode(random_bytes(16)));
    }

    public function headerValue(): string
    {
        return "'nonce-" . $this->value . "'";
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
