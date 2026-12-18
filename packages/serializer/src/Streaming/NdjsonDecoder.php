<?php

declare(strict_types=1);

namespace Renesans\Serializer\Streaming;

use Generator;
use InvalidArgumentException;
use JsonException;
use Renesans\Serializer\Denormalizer;
use Renesans\Serializer\Exception\MalformedPayloadException;
use Renesans\Serializer\Exception\MappingException;

final class NdjsonDecoder extends AbstractStreamDecoder
{
    private readonly Denormalizer $denormalizer;

    public function __construct(
        private readonly int $maxLineBytes = 1048576,
        private readonly int $maxDepth = 512,
        ?Denormalizer $denormalizer = null,
        int $chunkSize = 8192,
    ) {
        parent::__construct($chunkSize);

        if ($maxLineBytes < 1) {
            throw new InvalidArgumentException('Maximum NDJSON line size must be greater than zero');
        }

        if ($maxDepth < 1) {
            throw new InvalidArgumentException('Maximum JSON depth must be greater than zero');
        }

        $this->denormalizer = $denormalizer ?? new Denormalizer();
    }

    /**
     * @return Generator<int, mixed>
     */
    public function decode(mixed $source, ?callable $mapper = null): Generator
    {
        $buffer = '';
        $lineNumber = 0;
        $bufferStartOffset = 0;

        foreach ($this->chunks($source) as $chunk) {
            if ($chunk === '') {
                continue;
            }

            $buffer .= $chunk;

            while (($newline = strpos($buffer, "\n")) !== false) {
                $rawLine = substr($buffer, 0, $newline);
                $lineOffset = $bufferStartOffset;
                $buffer = substr($buffer, $newline + 1);
                $bufferStartOffset += $newline + 1;
                $lineNumber++;

                if (strlen($rawLine) > $this->maxLineBytes) {
                    throw new MalformedPayloadException(sprintf(
                        'NDJSON line %d exceeds maximum size of %d bytes (byte %d)',
                        $lineNumber,
                        $this->maxLineBytes,
                        $lineOffset,
                    ));
                }

                $line = str_ends_with($rawLine, "\r") ? substr($rawLine, 0, -1) : $rawLine;

                if (trim($line) === '') {
                    continue;
                }

                $value = $this->decodeLine($line, $lineNumber, $lineOffset);
                yield $mapper !== null ? $mapper($value, $lineNumber) : $value;
            }

            if (strlen($buffer) > $this->maxLineBytes) {
                throw new MalformedPayloadException(sprintf(
                    'NDJSON line %d exceeds maximum size of %d bytes (byte %d)',
                    $lineNumber + 1,
                    $this->maxLineBytes,
                    $bufferStartOffset,
                ));
            }
        }

        if ($buffer !== '') {
            $lineOffset = $bufferStartOffset;
            $lineNumber++;
            $line = str_ends_with($buffer, "\r") ? substr($buffer, 0, -1) : $buffer;

            if (trim($line) !== '') {
                $value = $this->decodeLine($line, $lineNumber, $lineOffset);
                yield $mapper !== null ? $mapper($value, $lineNumber) : $value;
            }
        }
    }

    /**
     * @param class-string $class
     * @return Generator<int, object>
     */
    public function decodeTo(mixed $source, string $class): Generator
    {
        return $this->decode($source, function (mixed $value, int $lineNumber) use ($class): object {
            if (!is_array($value)) {
                throw new MalformedPayloadException(sprintf(
                    'NDJSON line %d must decode to an object or array to map to %s, got %s',
                    $lineNumber,
                    $class,
                    get_debug_type($value),
                ));
            }

            try {
                return $this->denormalizer->denormalize($value, $class);
            } catch (MappingException $exception) {
                throw new MappingException(
                    sprintf('NDJSON line %d: %s', $lineNumber, $exception->getMessage()),
                    0,
                    $exception,
                );
            }
        });
    }

    private function decodeLine(string $line, int $lineNumber, int $lineOffset): mixed
    {
        try {
            return json_decode($line, true, max(1, $this->maxDepth), JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new MalformedPayloadException(
                sprintf(
                    'Malformed NDJSON at line %d (byte %d): %s',
                    $lineNumber,
                    $lineOffset,
                    $exception->getMessage(),
                ),
                0,
                $exception,
            );
        }
    }
}
