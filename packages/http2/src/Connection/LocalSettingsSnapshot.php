<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use Renesans\Http2\Settings;

/**
 * Immutable local SETTINGS snapshot queued until the peer acknowledges it.
 */
final readonly class LocalSettingsSnapshot
{
    /**
     * @param array<int, int> $extraSettings
     */
    public function __construct(
        public Settings $settings,
        public array $extraSettings,
    ) {
    }
}
