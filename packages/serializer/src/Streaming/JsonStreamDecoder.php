<?php

declare(strict_types=1);

namespace Renesans\Serializer\Streaming;

use Generator;
use InvalidArgumentException;
use JsonException;
use Renesans\Serializer\Exception\MalformedPayloadException;

final class JsonStreamDecoder extends AbstractStreamDecoder
{
    public function __construct(
        private readonly int $maxItemBytes = 1048576,
        private readonly int $maxDepth = 512,
        int $chunkSize = 8192,
    ) {
        parent::__construct($chunkSize);

        if ($maxItemBytes < 1) {
            throw new InvalidArgumentException('Maximum JSON value size must be greater than zero');
        }

        if ($maxDepth < 1) {
            throw new InvalidArgumentException('Maximum JSON depth must be greater than zero');
        }
    }

    /**
     * @return Generator<int, mixed>
     */
    public function decode(mixed $source, ?callable $mapper = null): Generator
    {
        return $this->decodeSequence($source, $mapper);
    }

    /**
     * @return Generator<int, mixed>
     */
    public function decodeSequence(mixed $source, ?callable $mapper = null): Generator
    {
        $index = 0;

        foreach ($this->scanSequence($source) as $entry) {
            $value = $this->decodeValue($entry);
            yield $mapper !== null ? $mapper($value, $index) : $value;
            $index++;
        }
    }

    /**
     * @return Generator<int, mixed>
     */
    public function decodeArrayElements(mixed $source, ?callable $mapper = null): Generator
    {
        $index = 0;

        foreach ($this->scanArray($source) as $entry) {
            $value = $this->decodeValue($entry);
            yield $mapper !== null ? $mapper($value, $index) : $value;
            $index++;
        }
    }

    /**
     * @param array{raw: string, offset: int, line: int} $entry
     */
    private function decodeValue(array $entry): mixed
    {
        try {
            return json_decode($entry['raw'], true, max(1, $this->maxDepth), JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new MalformedPayloadException(
                sprintf(
                    'Malformed JSON stream at line %d (byte %d): %s',
                    $entry['line'],
                    $entry['offset'],
                    $exception->getMessage(),
                ),
                0,
                $exception,
            );
        }
    }

    /**
     * @return Generator<int, array{raw: string, offset: int, line: int}>
     */
    private function scanSequence(mixed $source): Generator
    {
        $state = 'idle';
        $raw = '';
        $rawOffset = 0;
        $rawLine = 1;
        $offset = 0;
        $line = 1;
        $depth = 0;
        $inString = false;
        $escaped = false;
        $literal = '';
        $literalIndex = 0;

        foreach ($this->chunks($source) as $chunk) {
            $length = strlen($chunk);

            for ($i = 0; $i < $length; $i++) {
                $char = $chunk[$i];

                if ($state === 'number' && !self::isNumberChar($char)) {
                    $entry = ['raw' => $raw, 'offset' => $rawOffset, 'line' => $rawLine];
                    $raw = '';
                    $state = 'idle';
                    yield $entry;
                }

                if ($state === 'idle') {
                    if (self::isWhitespace($char)) {
                    } elseif ($char === '"') {
                        $raw = $char;
                        $rawOffset = $offset;
                        $rawLine = $line;
                        $inString = true;
                        $escaped = false;
                        $state = 'string';
                    } elseif ($char === '{' || $char === '[') {
                        $raw = $char;
                        $rawOffset = $offset;
                        $rawLine = $line;
                        $depth = 1;
                        $inString = false;
                        $escaped = false;
                        $state = 'container';
                    } elseif ($char === 't' || $char === 'f' || $char === 'n') {
                        $literal = match ($char) {
                            't' => 'true',
                            'f' => 'false',
                            default => 'null',
                        };
                        $raw = $char;
                        $rawOffset = $offset;
                        $rawLine = $line;
                        $literalIndex = 1;
                        $state = 'literal';
                    } elseif ($char === '-' || ($char >= '0' && $char <= '9')) {
                        $raw = $char;
                        $rawOffset = $offset;
                        $rawLine = $line;
                        $state = 'number';
                    } else {
                        throw new MalformedPayloadException(sprintf(
                            'Malformed JSON stream at line %d (byte %d): unexpected character "%s"',
                            $line,
                            $offset,
                            $char,
                        ));
                    }
                } elseif ($state === 'string') {
                    $raw .= $char;

                    if (strlen($raw) > $this->maxItemBytes) {
                        throw $this->itemTooLarge($rawLine, $rawOffset);
                    }

                    if ($escaped) {
                        $escaped = false;
                    } elseif ($char === '\\') {
                        $escaped = true;
                    } elseif ($char === '"') {
                        $entry = ['raw' => $raw, 'offset' => $rawOffset, 'line' => $rawLine];
                        $raw = '';
                        $state = 'idle';
                        yield $entry;
                    }
                } elseif ($state === 'container') {
                    $raw .= $char;

                    if (strlen($raw) > $this->maxItemBytes) {
                        throw $this->itemTooLarge($rawLine, $rawOffset);
                    }

                    if ($inString) {
                        if ($escaped) {
                            $escaped = false;
                        } elseif ($char === '\\') {
                            $escaped = true;
                        } elseif ($char === '"') {
                            $inString = false;
                        }
                    } elseif ($char === '"') {
                        $inString = true;
                        $escaped = false;
                    } elseif ($char === '{' || $char === '[') {
                        $depth++;
                    } elseif ($char === '}' || $char === ']') {
                        $depth--;

                        if ($depth === 0) {
                            $entry = ['raw' => $raw, 'offset' => $rawOffset, 'line' => $rawLine];
                            $raw = '';
                            $state = 'idle';
                            yield $entry;
                        }
                    }
                } elseif ($state === 'literal') {
                    $expected = $literal[$literalIndex] ?? '';

                    if ($char !== $expected) {
                        throw new MalformedPayloadException(sprintf(
                            'Malformed JSON stream at line %d (byte %d): unexpected character "%s" in literal',
                            $line,
                            $offset,
                            $char,
                        ));
                    }

                    $raw .= $char;
                    $literalIndex++;

                    if ($literalIndex === strlen($literal)) {
                        $entry = ['raw' => $raw, 'offset' => $rawOffset, 'line' => $rawLine];
                        $raw = '';
                        $state = 'idle';
                        yield $entry;
                    }
                } elseif ($state === 'number') {
                    $raw .= $char;

                    if (strlen($raw) > $this->maxItemBytes) {
                        throw $this->itemTooLarge($rawLine, $rawOffset);
                    }
                }

                $offset++;

                if ($char === "\n") {
                    $line++;
                }
            }
        }

        if ($state === 'number') {
            yield ['raw' => $raw, 'offset' => $rawOffset, 'line' => $rawLine];

            return;
        }

        if ($state !== 'idle') {
            throw new MalformedPayloadException(sprintf(
                'Malformed JSON stream at line %d (byte %d): unexpected end of input',
                $line,
                $offset,
            ));
        }
    }

    /**
     * @return Generator<int, array{raw: string, offset: int, line: int}>
     */
    private function scanArray(mixed $source): Generator
    {
        $started = false;
        $done = false;
        $raw = '';
        $rawOffset = 0;
        $rawLine = 1;
        $offset = 0;
        $line = 1;
        $depth = 0;
        $inString = false;
        $escaped = false;
        $afterComma = false;

        foreach ($this->chunks($source) as $chunk) {
            $length = strlen($chunk);

            for ($i = 0; $i < $length; $i++) {
                $char = $chunk[$i];

                if (!$started) {
                    if (self::isWhitespace($char)) {
                    } elseif ($char === '[') {
                        $started = true;
                    } else {
                        throw new MalformedPayloadException(sprintf(
                            'Malformed JSON stream at line %d (byte %d): expected "[" to start JSON array, got "%s"',
                            $line,
                            $offset,
                            $char,
                        ));
                    }
                } elseif ($done) {
                    if (!self::isWhitespace($char)) {
                        throw new MalformedPayloadException(sprintf(
                            'Malformed JSON stream at line %d (byte %d): unexpected character "%s" after JSON array',
                            $line,
                            $offset,
                            $char,
                        ));
                    }
                } elseif (!$inString && $depth === 0) {
                    if ($raw === '' && self::isWhitespace($char)) {
                    } elseif ($char === ',') {
                        $trimmed = trim($raw);

                        if ($trimmed === '') {
                            throw new MalformedPayloadException(sprintf(
                                'Malformed JSON stream at line %d (byte %d): unexpected "," in JSON array',
                                $line,
                                $offset,
                            ));
                        }

                        $entry = ['raw' => $trimmed, 'offset' => $rawOffset, 'line' => $rawLine];
                        $raw = '';
                        $afterComma = true;
                        yield $entry;
                    } elseif ($char === ']') {
                        $trimmed = trim($raw);

                        if ($trimmed === '') {
                            if ($afterComma) {
                                throw new MalformedPayloadException(sprintf(
                                    'Malformed JSON stream at line %d (byte %d): trailing comma in JSON array',
                                    $line,
                                    $offset,
                                ));
                            }

                            $done = true;
                        } else {
                            $entry = ['raw' => $trimmed, 'offset' => $rawOffset, 'line' => $rawLine];
                            $raw = '';
                            $done = true;
                            yield $entry;
                        }
                    } else {
                        if ($raw === '') {
                            $rawOffset = $offset;
                            $rawLine = $line;
                            $afterComma = false;
                        }

                        $raw .= $char;

                        if (strlen($raw) > $this->maxItemBytes) {
                            throw $this->itemTooLarge($rawLine, $rawOffset);
                        }

                        if ($char === '"') {
                            $inString = true;
                            $escaped = false;
                        } elseif ($char === '{' || $char === '[') {
                            $depth++;
                        }
                    }
                } else {
                    $raw .= $char;

                    if (strlen($raw) > $this->maxItemBytes) {
                        throw $this->itemTooLarge($rawLine, $rawOffset);
                    }

                    if ($inString) {
                        if ($escaped) {
                            $escaped = false;
                        } elseif ($char === '\\') {
                            $escaped = true;
                        } elseif ($char === '"') {
                            $inString = false;
                        }
                    } elseif ($char === '"') {
                        $inString = true;
                        $escaped = false;
                    } elseif ($char === '{' || $char === '[') {
                        $depth++;
                    } elseif ($char === '}' || $char === ']') {
                        $depth--;
                    }
                }

                $offset++;

                if ($char === "\n") {
                    $line++;
                }
            }
        }

        if (!$started) {
            throw new MalformedPayloadException(sprintf(
                'Malformed JSON stream at line %d (byte %d): expected "[" to start JSON array',
                $line,
                $offset,
            ));
        }

        if (!$done) {
            throw new MalformedPayloadException(sprintf(
                'Malformed JSON stream at line %d (byte %d): unexpected end of JSON array',
                $line,
                $offset,
            ));
        }
    }

    private function itemTooLarge(int $line, int $offset): MalformedPayloadException
    {
        return new MalformedPayloadException(sprintf(
            'JSON value exceeds maximum size of %d bytes at line %d (byte %d)',
            $this->maxItemBytes,
            $line,
            $offset,
        ));
    }

    private static function isWhitespace(string $char): bool
    {
        return $char === ' ' || $char === "\t" || $char === "\n" || $char === "\r";
    }

    private static function isNumberChar(string $char): bool
    {
        return ($char >= '0' && $char <= '9')
            || $char === '-'
            || $char === '+'
            || $char === '.'
            || $char === 'e'
            || $char === 'E';
    }
}
