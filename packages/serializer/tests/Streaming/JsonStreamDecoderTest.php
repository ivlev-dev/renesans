<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Streaming;

use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Stream;
use Renesans\Serializer\Exception\MalformedPayloadException;
use Renesans\Serializer\Streaming\JsonStreamDecoder;
use Renesans\Serializer\Streaming\StreamDecoderInterface;

final class JsonStreamDecoderTest extends TestCase
{
    #[Test]
    public function decodesConcatenatedAndWhitespaceSeparatedValuesAcrossOneByteChunks(): void
    {
        $rawValues = [
            <<<'JSON'
{"a":1,"b":[true,false,null],"s":"line\n\"quote\" \\ unicode \u00e9 \uD83D\uDE00"}
JSON,
            '{"nested":{"x":[1,2,{"y":"z"}]}}',
            '"hello"',
            '123',
            '-4.5e2',
            'true',
            'null',
        ];
        $stream = implode(" \n\t", $rawValues);
        $expected = array_map(
            static fn (string $raw): mixed => json_decode($raw, true, 512, JSON_THROW_ON_ERROR),
            $rawValues,
        );

        $decoder = new JsonStreamDecoder();
        $source = $this->withEmptyChunks(str_split($stream));
        $actual = iterator_to_array($decoder->decode($source));

        self::assertSame($expected, array_values($actual));
        self::assertSame($expected, array_values(iterator_to_array($decoder->decodeSequence(str_split($stream)))));
    }

    #[Test]
    public function supportsMapperWithIndex(): void
    {
        $decoder = new JsonStreamDecoder();

        $result = iterator_to_array($decoder->decode(
            ['{"v":', '1}{"v":2}'],
            static fn (array $value, int $index): string => $index . '=' . $value['v'],
        ));

        self::assertSame(['0=1', '1=2'], $result);
    }

    #[Test]
    public function streamsTopLevelArrayElementsEquivalentToJsonDecode(): void
    {
        $data = [
            [
                'id' => 1,
                'unicode' => 'Привет, мир',
                'escaped' => "quote \" backslash \\ slash /",
                'nested' => [
                    'list' => [1, 2.5, -3.25e4, true, false, null],
                    'object' => ['key' => ['deep' => ['a', 'b', ['c' => 'd']]]],
                ],
            ],
            [],
            'line1\nline2\tend',
            0,
            null,
        ];
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $expected = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($expected);

        $decoder = new JsonStreamDecoder();
        $actual = iterator_to_array($decoder->decodeArrayElements($this->withEmptyChunks(str_split($json))));

        self::assertSame(array_values($expected), array_values($actual));

        $mixedChunks = $this->mixedChunks($json);
        self::assertSame(array_values($expected), array_values(iterator_to_array($decoder->decodeArrayElements($mixedChunks))));
    }

    #[Test]
    public function preservesEscapesAndUnicodeInsideArrayElements(): void
    {
        $json = <<<'JSON'
["\u00e9", "a\"b", "c\\d", "line\nbreak", [1,2], {"k":"[},]{"}, {"a":"\\\""}, -1.2E+3, false, null]
JSON;
        $expected = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($expected);

        $decoder = new JsonStreamDecoder();
        $actual = iterator_to_array($decoder->decodeArrayElements(str_split($json)));

        self::assertSame($expected, array_values($actual));
    }

    #[Test]
    public function handlesEmptyArrayAndSingleElementWithScalarElements(): void
    {
        $decoder = new JsonStreamDecoder();

        self::assertSame([], iterator_to_array($decoder->decodeArrayElements(['[', ' ]'])));
        self::assertSame([42], array_values(iterator_to_array($decoder->decodeArrayElements([' [ 42 ] ']))));
        self::assertSame(['x'], array_values(iterator_to_array($decoder->decodeArrayElements(['["x"]']))));
    }

    #[Test]
    public function decodesFromResourceAndPsr7Stream(): void
    {
        $data = '{"a":1}{"b":[2,3]}';
        $decoder = new JsonStreamDecoder();

        $resource = fopen('php://memory', 'r+');
        self::assertIsResource($resource);
        fwrite($resource, $data);
        rewind($resource);

        try {
            $fromResource = iterator_to_array($decoder->decode($resource));
        } finally {
            fclose($resource);
        }

        $fromStream = iterator_to_array($decoder->decode(new Stream($data)));
        $arrayFromStream = iterator_to_array($decoder->decodeArrayElements(new Stream('[{"id":1},{"id":2}]')));

        self::assertSame([['a' => 1], ['b' => [2, 3]]], array_values($fromResource));
        self::assertSame([['a' => 1], ['b' => [2, 3]]], array_values($fromStream));
        self::assertSame([['id' => 1], ['id' => 2]], array_values($arrayFromStream));
    }

    #[Test]
    public function emptySequenceInputYieldsNothing(): void
    {
        $decoder = new JsonStreamDecoder();

        self::assertSame([], iterator_to_array($decoder->decode([])));
        self::assertSame([], iterator_to_array($decoder->decode([" \n\t\r"])));
    }

    #[Test]
    public function rejectsMalformedJsonSequenceValuesWithContext(): void
    {
        $decoder = new JsonStreamDecoder();

        $cases = [
            ['{"a":1', 'unexpected end'],
            ['tru', 'unexpected end'],
            [']', 'unexpected character'],
            ['{"a":01}', 'Malformed JSON stream at line 1'],
            ["{\"a\":1}\n{\"b\":}", 'line 2'],
            ['["unterminated]', 'unexpected end of input'],
        ];

        foreach ($cases as [$input, $expectedMessage]) {
            try {
                iterator_to_array($decoder->decode(str_split($input)));
                self::fail('Expected malformed JSON exception for input: ' . $input);
            } catch (MalformedPayloadException $exception) {
                self::assertStringContainsString($expectedMessage, $exception->getMessage());
                self::assertStringContainsString('byte', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function rejectsInvalidTopLevelArrayStructures(): void
    {
        $decoder = new JsonStreamDecoder();

        $cases = [
            ['{"a":1}', 'expected "["'],
            ['[1,]', 'trailing comma'],
            ['[1,,2]', 'unexpected ","'],
            ['[,1]', 'unexpected ","'],
            ['[1', 'unexpected end of JSON array'],
            ['[1] extra', 'after JSON array'],
            ["[\n{\n\"a\":\n}\n]", 'line 2'],
            ['[1 2]', 'Malformed JSON stream at line 1'],
            ['[{"a":1} {"b":2}]', 'Malformed JSON stream at line 1'],
        ];

        foreach ($cases as [$input, $expectedMessage]) {
            try {
                iterator_to_array($decoder->decodeArrayElements(str_split($input)));
                self::fail('Expected malformed JSON array exception for input: ' . $input);
            } catch (MalformedPayloadException $exception) {
                self::assertStringContainsString($expectedMessage, $exception->getMessage());
            }
        }
    }

    #[Test]
    public function rejectsEmptyInputForArrayElements(): void
    {
        $decoder = new JsonStreamDecoder();

        $this->expectException(MalformedPayloadException::class);
        $this->expectExceptionMessage('expected "["');

        iterator_to_array($decoder->decodeArrayElements(['  ']));
    }

    #[Test]
    public function enforcesMaximumValueSizeForSequenceAndArrayElements(): void
    {
        $decoder = new JsonStreamDecoder(maxItemBytes: 32);

        try {
            iterator_to_array($decoder->decode(['"' . str_repeat('a', 64) . '"']));
            self::fail('Expected size limit exception');
        } catch (MalformedPayloadException $exception) {
            self::assertStringContainsString('maximum size of 32 bytes', $exception->getMessage());
        }

        try {
            iterator_to_array($decoder->decodeArrayElements(['[{"k":"' . str_repeat('b', 64) . '"}]']));
            self::fail('Expected size limit exception');
        } catch (MalformedPayloadException $exception) {
            self::assertStringContainsString('maximum size of 32 bytes', $exception->getMessage());
        }

        self::assertSame(
            [['a' => 1]],
            array_values(iterator_to_array((new JsonStreamDecoder(maxItemBytes: 7))->decodeArrayElements(['[{"a":1}]']))),
        );
    }

    #[Test]
    public function rejectsInvalidSourceChunksAndOptions(): void
    {
        $decoder = new JsonStreamDecoder();

        self::assertInstanceOf(StreamDecoderInterface::class, $decoder);

        try {
            iterator_to_array($decoder->decode(42));
            self::fail('Expected invalid source exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            iterator_to_array($decoder->decode($this->invalidChunks()));
            self::fail('Expected invalid chunk exception');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('chunk must be a string', $exception->getMessage());
        }

        try {
            new JsonStreamDecoder(maxItemBytes: 0);
            self::fail('Expected invalid limit exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);

        new JsonStreamDecoder(1024, 0);
    }

    /**
     * @param list<string> $chunks
     * @return Generator<int, string>
     */
    private function withEmptyChunks(array $chunks): Generator
    {
        yield '';

        foreach ($chunks as $chunk) {
            yield $chunk;
            yield '';
        }
    }

    /**
     * @return Generator<int, string>
     */
    private function mixedChunks(string $data): Generator
    {
        $sizes = [1, 2, 5, 3, 11, 7];
        $offset = 0;
        $length = strlen($data);
        $index = 0;

        while ($offset < $length) {
            $size = $sizes[$index % count($sizes)];
            yield '';
            yield substr($data, $offset, $size);
            $offset += $size;
            $index++;
        }
    }

    /**
     * @return Generator<int, mixed>
     */
    private function invalidChunks(): Generator
    {
        yield '{"a":1}';
        yield ['not-a-string'];
    }
}
