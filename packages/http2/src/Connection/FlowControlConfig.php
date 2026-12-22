<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

/**
 * Per-connection flow-control thresholds and initial windows.
 */
final readonly class FlowControlConfig
{
    public function __construct(
        public int $localInitialWindowSize = 65535,
        public int $peerInitialWindowSize = 65535,
        public int $connectionSendWindow = 65535,
        public int $connectionReceiveWindow = 65535,
        public int $connectionCreditThreshold = 16384,
        public int $connectionCreditLowWatermark = 0,
        public int $streamCreditThreshold = 16384,
        public int $streamCreditLowWatermark = 0,
    ) {
    }
}
