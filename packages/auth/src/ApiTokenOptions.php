<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;

final readonly class ApiTokenOptions
{
    public const int DEFAULT_TTL = 2592000;

    public function __construct(
        public string $prefix = 'rnsp_',
        public ?int $defaultTtl = self::DEFAULT_TTL,
        public int $selectorBytes = 16,
        public int $tokenBytes = 32,
    ) {
        if ($prefix === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $prefix) !== 1) {
            throw new InvalidArgumentException('API token prefix must be a non-empty alphanumeric, underscore, or dash string.');
        }

        if ($defaultTtl !== null && $defaultTtl < 1) {
            throw new InvalidArgumentException('API token default TTL must be positive.');
        }

        if ($selectorBytes < 8 || $selectorBytes > 64) {
            throw new InvalidArgumentException('API token selector size must be between 8 and 64 bytes.');
        }

        if ($tokenBytes < 16 || $tokenBytes > 64) {
            throw new InvalidArgumentException('API token secret size must be between 16 and 64 bytes.');
        }
    }
}
