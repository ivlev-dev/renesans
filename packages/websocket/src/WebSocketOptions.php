<?php

declare(strict_types=1);

namespace Renesans\WebSocket;

final class WebSocketOptions
{
    /**
     * @param list<string> $subprotocols
     */
    public function __construct(
        public readonly int $maxFrameBytes = 1_048_576,
        public readonly int $maxMessageBytes = 16_777_216,
        public readonly array $subprotocols = [],
        public readonly bool $autoPong = true,
    ) {
        if ($maxFrameBytes < 1) {
            throw new \InvalidArgumentException('Max frame bytes must be at least 1');
        }

        if ($maxMessageBytes < 1) {
            throw new \InvalidArgumentException('Max message bytes must be at least 1');
        }

        $seen = [];

        foreach ($subprotocols as $index => $protocol) {
            if ($protocol === '') {
                throw new \InvalidArgumentException('Subprotocol must be a non-empty string');
            }

            if (\preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $protocol) !== 1) {
                throw new \InvalidArgumentException('Invalid subprotocol token: ' . $protocol);
            }

            if (isset($seen[$protocol])) {
                throw new \InvalidArgumentException('Duplicate subprotocol: ' . $protocol);
            }

            $seen[$protocol] = true;
        }
    }
}
