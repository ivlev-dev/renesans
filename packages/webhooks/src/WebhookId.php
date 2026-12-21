<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;

final class WebhookId
{
    private const string PATTERN = '/^[A-Za-z0-9._:\-]+$/';

    public static function generate(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-'
            . substr($hex, 8, 4) . '-'
            . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-'
            . substr($hex, 20, 12);
    }

    public static function isValid(string $id): bool
    {
        return $id !== ''
            && strlen($id) <= 191
            && preg_match(self::PATTERN, $id) === 1;
    }

    public static function assertValid(string $id, string $label = 'Webhook identifier'): void
    {
        if (!self::isValid($id)) {
            throw new InvalidArgumentException(sprintf(
                '%s must be 1-191 characters of [A-Za-z0-9._:-]',
                $label,
            ));
        }
    }
}
