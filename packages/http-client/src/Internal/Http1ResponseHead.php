<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

final class Http1ResponseHead
{
    public const string BODY_NONE = 'none';

    public const string BODY_LENGTH = 'length';

    public const string BODY_CHUNKED = 'chunked';

    public const string BODY_CLOSE = 'close';

    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $version,
        public readonly string $reason,
        public readonly array $headers,
        public readonly string $bodyMode,
        public readonly ?int $contentLength,
        public readonly bool $connectionClose = false,
    ) {
    }
}
