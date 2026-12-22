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
        $state = [
            'state' => 'idle',
            'raw' => '',
            'rawOffset' => 0,
            'rawLine' => 1,
            'literal' => '',
            'literalIndex' => 0,
            'depth' => 0,
            'inString' => false,
            'escaped' => false,
            'offset' => 0,
            'line' => 1,
        ];

        foreach ($this->chunks($source) as $chunk) {
            $length = strlen($chunk);

            for ($i = 0; $i < $length; $i++) {
                $char = $chunk[$i];

                if ($state['state'] === 'number' && !self::isNumberChar($char)) {
                    $entry = self::stateEntry($state);
                    $state['raw'] = '';
                    $state['state'] = 'idle';
                    yield $entry;
                }

                $entry = $this->processSequenceChar($char, $state);

                if ($entry !== null) {
                    yield $entry;
                }

                $state['offset']++;

                if ($char === "\n") {
                    $state['line']++;
                }
            }
        }

        if ($state['state'] === 'number') {
            yield self::stateEntry($state);

            return;
        }

        if ($state['state'] !== 'idle') {
            throw new MalformedPayloadException(sprintf(
                'Malformed JSON stream at line %d (byte %d): unexpected end of input',
                $state['line'],
                $state['offset'],
            ));
        }
    }

    /**
     * @param array{
     *     state: string,
     *     raw: string,
     *     rawOffset: int,
     *     rawLine: int,
     *     literal: string,
     *     literalIndex: int,
     *     depth: int,
     *     inString: bool,
     *     escaped: bool,
     *     offset: int,
     *     line: int
     * } $state
     * @return array{raw: string, offset: int, line: int}|null
     */
    private function processSequenceChar(string $char, array &$state): ?array
    {
        if ($state['state'] === 'idle') {
            $this->processIdleChar($char, $state);

            return null;
        }

        if ($state['state'] === 'string') {
            return $this->processStringChar($char, $state);
        }

        if ($state['state'] === 'container') {
            return $this->processContainerChar($char, $state);
        }

        if ($state['state'] === 'literal') {
            return $this->processLiteralChar($char, $state);
        }

        if ($state['state'] === 'number') {
            $state['raw'] .= $char;

            if (strlen($state['raw']) > $this->maxItemBytes) {
                throw $this->itemTooLarge($state['rawLine'], $state['rawOffset']);
            }
        }

        return null;
    }

    /**
     * @param array{
     *     state: string,
     *     raw: string,
     *     rawOffset: int,
     *     rawLine: int,
     *     literal: string,
     *     literalIndex: int,
     *     depth: int,
     *     inString: bool,
     *     escaped: bool,
     *     offset: int,
     *     line: int
     * } $state
     */
    private function processIdleChar(string $char, array &$state): void
    {
        if (self::isWhitespace($char)) {
            return;
        }

        if ($char === '"') {
            $state['raw'] = $char;
            $state['rawOffset'] = $state['offset'];
            $state['rawLine'] = $state['line'];
            $state['inString'] = true;
            $state['escaped'] = false;
            $state['state'] = 'string';

            return;
        }

        if ($char === '{' || $char === '[') {
            $state['raw'] = $char;
            $state['rawOffset'] = $state['offset'];
            $state['rawLine'] = $state['line'];
            $state['depth'] = 1;
            $state['inString'] = false;
            $state['escaped'] = false;
            $state['state'] = 'container';

            return;
        }

        if ($char === 't' || $char === 'f' || $char === 'n') {
            $state['literal'] = match ($char) {
                't' => 'true',
                'f' => 'false',
                default => 'null',
            };
            $state['raw'] = $char;
            $state['rawOffset'] = $state['offset'];
            $state['rawLine'] = $state['line'];
            $state['literalIndex'] = 1;
            $state['state'] = 'literal';

            return;
        }

        if ($char === '-' || ($char >= '0' && $char <= '9')) {
            $state['raw'] = $char;
            $state['rawOffset'] = $state['offset'];
            $state['rawLine'] = $state['line'];
            $state['state'] = 'number';

            return;
        }

        throw new MalformedPayloadException(sprintf(
            'Malformed JSON stream at line %d (byte %d): unexpected character "%s"',
            $state['line'],
            $state['offset'],
            $char,
        ));
    }

    /**
     * @param array{
     *     state: string,
     *     raw: string,
     *     rawOffset: int,
     *     rawLine: int,
     *     literal: string,
     *     literalIndex: int,
     *     depth: int,
     *     inString: bool,
     *     escaped: bool,
     *     offset: int,
     *     line: int
     * } $state
     * @return array{raw: string, offset: int, line: int}|null
     */
    private function processStringChar(string $char, array &$state): ?array
    {
        $state['raw'] .= $char;

        if (strlen($state['raw']) > $this->maxItemBytes) {
            throw $this->itemTooLarge($state['rawLine'], $state['rawOffset']);
        }

        if ($state['escaped']) {
            $state['escaped'] = false;
        } elseif ($char === '\\') {
            $state['escaped'] = true;
        } elseif ($char === '"') {
            $entry = self::stateEntry($state);
            $state['raw'] = '';
            $state['state'] = 'idle';

            return $entry;
        }

        return null;
    }

    /**
     * @param array{
     *     state: string,
     *     raw: string,
     *     rawOffset: int,
     *     rawLine: int,
     *     literal: string,
     *     literalIndex: int,
     *     depth: int,
     *     inString: bool,
     *     escaped: bool,
     *     offset: int,
     *     line: int
     * } $state
     * @return array{raw: string, offset: int, line: int}|null
     */
    private function processContainerChar(string $char, array &$state): ?array
    {
        $state['raw'] .= $char;

        if (strlen($state['raw']) > $this->maxItemBytes) {
            throw $this->itemTooLarge($state['rawLine'], $state['rawOffset']);
        }

        if ($state['inString']) {
            if ($state['escaped']) {
                $state['escaped'] = false;
            } elseif ($char === '\\') {
                $state['escaped'] = true;
            } elseif ($char === '"') {
                $state['inString'] = false;
            }
        } elseif ($char === '"') {
            $state['inString'] = true;
            $state['escaped'] = false;
        } elseif ($char === '{' || $char === '[') {
            $state['depth']++;
        } elseif ($char === '}' || $char === ']') {
            $state['depth']--;

            if ($state['depth'] === 0) {
                $entry = self::stateEntry($state);
                $state['raw'] = '';
                $state['state'] = 'idle';

                return $entry;
            }
        }

        return null;
    }

    /**
     * @param array{
     *     state: string,
     *     raw: string,
     *     rawOffset: int,
     *     rawLine: int,
     *     literal: string,
     *     literalIndex: int,
     *     depth: int,
     *     inString: bool,
     *     escaped: bool,
     *     offset: int,
     *     line: int
     * } $state
     * @return array{raw: string, offset: int, line: int}|null
     */
    private function processLiteralChar(string $char, array &$state): ?array
    {
        $expected = $state['literal'][$state['literalIndex']] ?? '';

        if ($char !== $expected) {
            throw new MalformedPayloadException(sprintf(
                'Malformed JSON stream at line %d (byte %d): unexpected character "%s" in literal',
                $state['line'],
                $state['offset'],
                $char,
            ));
        }

        $state['raw'] .= $char;
        $state['literalIndex']++;

        if ($state['literalIndex'] === strlen($state['literal'])) {
            $entry = self::stateEntry($state);
            $state['raw'] = '';
            $state['state'] = 'idle';

            return $entry;
        }

        return null;
    }

    /**
     * @param array{
     *     state: string,
     *     raw: string,
     *     rawOffset: int,
     *     rawLine: int,
     *     literal: string,
     *     literalIndex: int,
     *     depth: int,
     *     inString: bool,
     *     escaped: bool,
     *     offset: int,
     *     line: int
     * } $state
     * @return array{raw: string, offset: int, line: int}
     */
    private static function stateEntry(array $state): array
    {
        return ['raw' => $state['raw'], 'offset' => $state['rawOffset'], 'line' => $state['rawLine']];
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
