<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Renesans\Webhooks\Exception\InvalidWebhookSecretException;

final class WebhookSecret
{
    public const int MIN_LENGTH = 32;

    public const int GENERATED_BYTES = 32;

    private readonly string $value;

    public function __construct(string $secret)
    {
        if (strlen($secret) < self::MIN_LENGTH) {
            throw new InvalidWebhookSecretException(sprintf(
                'Webhook secret must be at least %d bytes long',
                self::MIN_LENGTH,
            ));
        }

        if (preg_match('/[\x00-\x20\x7F]/', $secret) === 1) {
            throw new InvalidWebhookSecretException(
                'Webhook secret must not contain whitespace or control characters',
            );
        }

        $this->value = $secret;
    }

    public static function generate(): self
    {
        $bytes = random_bytes(self::GENERATED_BYTES);

        return new self(rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='));
    }

    /**
     * @param mixed $value
     */
    public static function fromMixed(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (!is_string($value)) {
            throw new InvalidWebhookSecretException('Webhook secret must be a string or WebhookSecret instance');
        }

        return new self($value);
    }

    public function reveal(): string
    {
        return $this->value;
    }

    public function redacted(): string
    {
        return '***' . substr($this->value, -4);
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->value, $other->value);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => $this->redacted()];
    }
}
