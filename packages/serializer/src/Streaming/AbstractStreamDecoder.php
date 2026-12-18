<?php

declare(strict_types=1);

namespace Renesans\Serializer\Streaming;

use Generator;
use InvalidArgumentException;
use Renesans\Serializer\Streaming\Internal\ChunkReader;

abstract class AbstractStreamDecoder implements StreamDecoderInterface
{
    public function __construct(
        protected readonly int $chunkSize = ChunkReader::DEFAULT_CHUNK_SIZE,
    ) {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Chunk size must be greater than zero');
        }
    }

    /**
     * @return Generator<int, string>
     */
    protected function chunks(mixed $source): Generator
    {
        return ChunkReader::chunks($source, $this->chunkSize);
    }
}
