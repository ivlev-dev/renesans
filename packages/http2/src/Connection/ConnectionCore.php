<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use Renesans\Http2\Settings;

/**
 * Aggregated shared HTTP/2 connection-layer state: role policy, SETTINGS,
 * stream registry, flow control, header block assembly and priority storage.
 */
final class ConnectionCore
{
    public readonly SettingsState $settings;

    public readonly StreamRegistry $streams;

    public readonly FlowControl $flow;

    public readonly HeaderBlockAssembler $headers;

    public readonly PriorityStore $priorities;

    /**
     * @param array<int, int> $extraSettings
     * @param (callable(int, int): void)|null $extensionValidator
     */
    public function __construct(
        public readonly Role $role,
        Settings $localSettings = new Settings(),
        array $extraSettings = [],
        ?callable $extensionValidator = null,
        ?FlowControlConfig $flowConfig = null,
        ?Settings $initialPeerSettings = null,
        int $maxContinuationFrames = 32,
        int $maxPriorityEntries = PriorityStore::DEFAULT_MAX_ENTRIES,
    ) {
        $this->settings = new SettingsState(
            $localSettings,
            $extraSettings,
            $extensionValidator,
            $initialPeerSettings,
        );
        $effectiveLocal = $this->settings->local();
        $effectivePeer = $this->settings->peer();
        $flowConfig ??= new FlowControlConfig(
            localInitialWindowSize: $effectiveLocal->initialWindowSize,
            peerInitialWindowSize: $effectivePeer->initialWindowSize,
            streamCreditThreshold: \min(16384, \max(1, $effectiveLocal->initialWindowSize)),
        );

        $this->streams = new StreamRegistry($role);
        $this->flow = new FlowControl($flowConfig);
        $this->headers = new HeaderBlockAssembler($maxContinuationFrames);
        $this->priorities = new PriorityStore($maxPriorityEntries);
    }
}
