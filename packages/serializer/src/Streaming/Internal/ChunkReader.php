<?php

declare(strict_types=1);

namespace Renesans\Serializer\Streaming\Internal;

use Generator;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class ChunkReader
{
    public const DEFAULT_CHUNK_SIZE = 8192;

    /**
     * @return Generator<int, string>
     */
    public static function chunks(mixed $source, int $chunkSize = self::DEFAULT_CHUNK_SIZE): Generator
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Chunk size must be greater than zero');
        }

        if ($source instanceof StreamInterface) {
            yield from self::fromStream($source, $chunkSize);

            return;
        }

        if (is_resource($source) && get_resource_type($source) === 'stream') {
            yield from self::fromResource($source, $chunkSize);

            return;
        }

        if (is_string($source)) {
            yield $source;

            return;
        }

        if (is_iterable($source)) {
            foreach ($source as $chunk) {
                if (!is_string($chunk)) {
                    throw new InvalidArgumentException(sprintf(
                        'Stream chunk must be a string, got %s',
                        get_debug_type($chunk),
                    ));
                }

                yield $chunk;
            }

            return;
        }

        throw new InvalidArgumentException(sprintf(
            'Source must be a string, iterable<string>, a stream resource or %s, got %s',
            StreamInterface::class,
            get_debug_type($source),
        ));
    }

    /**
     * @return Generator<int, string>
     */
    private static function fromStream(StreamInterface $stream, int $chunkSize): Generator
    {
        while (!$stream->eof()) {
            $chunk = $stream->read($chunkSize);

            if ($chunk === '') {
                break;
            }

            yield $chunk;
        }
    }

    /**
     * @param resource $resource
     * @return Generator<int, string>
     */
    private static function fromResource($resource, int $chunkSize): Generator
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Chunk size must be greater than zero');
        }

        while (!feof($resource)) {
            $chunk = fread($resource, max(1, $chunkSize));

            if ($chunk === false) {
                throw new RuntimeException('Unable to read from stream resource');
            }

            if ($chunk === '') {
                if (feof($resource)) {
                    break;
                }

                continue;
            }

            yield $chunk;
        }
    }
}
