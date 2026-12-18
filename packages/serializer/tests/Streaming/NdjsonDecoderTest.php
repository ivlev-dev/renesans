<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Streaming;

use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Stream;
use Renesans\Serializer\Exception\MalformedPayloadException;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\Tests\Streaming\Fixtures\StreamEventDto;
use Renesans\Serializer\Streaming\NdjsonDecoder;
use Renesans\Serializer\Streaming\StreamDecoderInterface;

final class NdjsonDecoderTest extends TestCase
{
    #[Test]
    public function decodesNdjsonAcrossSingleByteChunksWithBlankLinesAndCrlf(): void
    {
        $data = "\r\n{\"id\":1,\"event_name\":\"One\",\"note\":\"Привет \\\"мир\\\"\"}\r\n\n   \n"
            . "{\"id\":2,\"event_name\":\"Two\",\"nested\":[1,true,null,{\"k\":\"v\"}],\"note\":null}\n"
            . "{\"id\":3,\"event_name\":\"Three\"}";

        $decoder = new NdjsonDecoder();

        $values = iterator_to_array($decoder->decode(str_split($data)));
        $expected = [
            json_decode('{"id":1,"event_name":"One","note":"Привет \"мир\""}', true, 512, JSON_THROW_ON_ERROR),
            json_decode('{"id":2,"event_name":"Two","nested":[1,true,null,{"k":"v"}],"note":null}', true, 512, JSON_THROW_ON_ERROR),
            json_decode('{"id":3,"event_name":"Three"}', true, 512, JSON_THROW_ON_ERROR),
        ];

        self::assertSame($expected, array_values($values));
    }

    #[Test]
    public function handlesEmptyChunksMultipleLinesPerChunkAndMapper(): void
    {
        $decoder = new NdjsonDecoder();
        $chunks = ['{"id":1,"event_name":"A"}' . "\n", '', '{"id":2,"event_name":"B"}', "\n", '', ''];
        $chunks[] = '{"id":3,"event_name":"C"}';

        $lines = iterator_to_array($decoder->decode($chunks, static fn (array $value, int $line): string => $line . ':' . $value['event_name']));

        self::assertSame(['1:A', '2:B', '3:C'], $lines);
    }

    #[Test]
    public function decodesFromResourceAndPsr7Stream(): void
    {
        $data = "{\"id\":1,\"event_name\":\"A\"}\n{\"id\":2,\"event_name\":\"B\"}\n";
        $decoder = new NdjsonDecoder();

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

        $expected = [
            ['id' => 1, 'event_name' => 'A'],
            ['id' => 2, 'event_name' => 'B'],
        ];

        self::assertSame($expected, array_values($fromResource));
        self::assertSame($expected, array_values($fromStream));
    }

    #[Test]
    public function denormalizesIntoTypedDto(): void
    {
        $decoder = new NdjsonDecoder();
        $data = "{\"id\":\"7\",\"event_name\":\"Created\",\"note\":\"ok\"}\n{\"id\":8,\"event_name\":\"Updated\"}";

        $events = iterator_to_array($decoder->decodeTo(str_split($data), StreamEventDto::class));

        self::assertCount(2, $events);
        $first = $events[0];
        $second = $events[1];
        self::assertInstanceOf(StreamEventDto::class, $first);
        self::assertInstanceOf(StreamEventDto::class, $second);
        self::assertSame(7, $first->id);
        self::assertSame('Created', $first->name);
        self::assertSame('ok', $first->note);
        self::assertSame(8, $second->id);
        self::assertSame('Updated', $second->name);
        self::assertNull($second->note);
    }

    #[Test]
    public function reportsMappingErrorsWithLineNumber(): void
    {
        $decoder = new NdjsonDecoder();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('NDJSON line 2');

        iterator_to_array($decoder->decodeTo(
            "{\"id\":1,\"event_name\":\"A\"}\n{\"id\":\"bad\",\"event_name\":\"B\"}",
            StreamEventDto::class,
        ));
    }

    #[Test]
    public function rejectsNonObjectLineWhenMappingToClass(): void
    {
        $decoder = new NdjsonDecoder();

        $this->expectException(MalformedPayloadException::class);
        $this->expectExceptionMessage('line 1');

        iterator_to_array($decoder->decodeTo("\"scalar\"\n", StreamEventDto::class));
    }

    #[Test]
    public function reportsMalformedJsonWithLineNumberAndOffset(): void
    {
        $decoder = new NdjsonDecoder();

        $this->expectException(MalformedPayloadException::class);
        $this->expectExceptionMessage('line 2');
        $this->expectExceptionMessage('byte 8');

        iterator_to_array($decoder->decode("{\"a\":1}\n{bad}\n"));
    }

    #[Test]
    public function enforcesLineLengthLimitAcrossChunksAndOnCompleteLine(): void
    {
        $decoder = new NdjsonDecoder(maxLineBytes: 10);

        try {
            iterator_to_array($decoder->decode(['{"a":', '1234567890', "}\n"]));
            self::fail('Expected line limit exception');
        } catch (MalformedPayloadException $exception) {
            self::assertStringContainsString('line 1', $exception->getMessage());
            self::assertStringContainsString('maximum size', $exception->getMessage());
        }

        $this->expectException(MalformedPayloadException::class);
        $this->expectExceptionMessage('line 2');

        iterator_to_array($decoder->decode("{\"a\":1}\n{\"b\":12345678}\n"));
    }

    #[Test]
    public function emptyAndWhitespaceOnlyInputProduceNoValues(): void
    {
        $decoder = new NdjsonDecoder();

        self::assertSame([], iterator_to_array($decoder->decode([])));
        self::assertSame([], iterator_to_array($decoder->decode([" \n", "\r\n", '   '])));
    }

    #[Test]
    public function rejectsInvalidSourceAndInvalidChunks(): void
    {
        $decoder = new NdjsonDecoder();

        self::assertInstanceOf(StreamDecoderInterface::class, $decoder);

        try {
            iterator_to_array($decoder->decode(123));
            self::fail('Expected invalid source exception');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Source must be', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);

        iterator_to_array($decoder->decode($this->invalidChunks()));
    }

    #[Test]
    public function validatesConstructorOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NdjsonDecoder(maxLineBytes: 0);
    }

    /**
     * @return Generator<int, mixed>
     */
    private function invalidChunks(): Generator
    {
        yield '{"a":1}';
        yield 123;
    }
}
