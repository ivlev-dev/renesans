<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

/**
 * Completed HEADERS or PUSH_PROMISE header block assembled from CONTINUATION frames.
 */
final readonly class HeaderBlock
{
    public function __construct(
        public int $streamId,
        public string $block,
        public bool $endStream,
        public HeaderBlockType $type = HeaderBlockType::Headers,
        public ?int $promisedStreamId = null,
    ) {
    }
}
