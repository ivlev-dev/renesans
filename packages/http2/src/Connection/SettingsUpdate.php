<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use Renesans\Http2\Settings;

/**
 * Result of applying an incoming SETTINGS frame (or upgrade settings payload).
 */
final readonly class SettingsUpdate
{
    /**
     * @param array<int, int> $entries Raw entries present in the incoming frame.
     */
    public function __construct(
        public bool $acknowledged,
        public Settings $previous,
        public Settings $next,
        public array $entries,
        public int $initialWindowDelta,
        public ?LocalSettingsSnapshot $ackedLocal = null,
    ) {
    }

    public function has(int $id): bool
    {
        return \array_key_exists($id, $this->entries);
    }
}
