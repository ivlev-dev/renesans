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
use Renesans\Serializer\Tests\Streaming\Fixtures\StreamXmlItemDto;
use Renesans\Serializer\Streaming\StreamDecoderInterface;
use Renesans\Serializer\Streaming\XmlStreamDecoder;

final class XmlStreamDecoderTest extends TestCase
{
    #[Test]
    public function extractsRepeatedRecordsWithAttributesNestingCdataAndEntities(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<items>
  <item id="1"><name><![CDATA[Alpha & <tag>]]></name><meta><tag>a</tag><tag>b</tag></meta><empty/></item>
  <item id="2"><name>Бета &amp; &#160;тест</name><price>12</price></item>
  <item id="3"><name>Gamma</name></item>
</items>
XML;

        $decoder = new XmlStreamDecoder(recordElement: 'item');
        $records = iterator_to_array($decoder->decode($this->withEmptyChunks(str_split($xml))));

        self::assertSame([
            [
                '@id' => '1',
                'name' => 'Alpha & <tag>',
                'meta' => ['tag' => ['a', 'b']],
                'empty' => '',
            ],
            [
                '@id' => '2',
                'name' => "Бета & \u{00A0}тест",
                'price' => '12',
            ],
            [
                '@id' => '3',
                'name' => 'Gamma',
            ],
        ], array_values($records));
    }

    #[Test]
    public function handlesMultipleRecordsInOneChunkAndExplicitElementArgument(): void
    {
        $xml = '<root><item id="1"><name>A</name></item><item id="2"><name>B</name></item></root>';
        $decoder = new XmlStreamDecoder();

        $records = iterator_to_array($decoder->decode([$xml], 'item'));

        self::assertCount(2, $records);
        self::assertSame(['@id' => '1', 'name' => 'A'], $records[0]);
        self::assertSame(['@id' => '2', 'name' => 'B'], $records[1]);
    }

    #[Test]
    public function yieldsRootWhenNoElementNameIsConfigured(): void
    {
        $xml = '<root><child>value</child><child>second</child></root>';
        $decoder = new XmlStreamDecoder();

        $values = iterator_to_array($decoder->decode(str_split($xml)));

        self::assertSame(['child' => ['value', 'second']], $values[0]);
        self::assertCount(1, $values);
    }

    #[Test]
    public function yieldsNothingWhenConfiguredElementIsAbsent(): void
    {
        $decoder = new XmlStreamDecoder('item');

        self::assertSame([], iterator_to_array($decoder->decode(['<root><other>1</other></root>'])));
    }

    #[Test]
    public function decodesUtf8SplitAcrossSingleByteChunks(): void
    {
        $xml = '<items><item id="1"><name>Привет, мир! 😀</name></item></items>';
        $decoder = new XmlStreamDecoder('item');

        $records = iterator_to_array($decoder->decode(str_split($xml)));

        self::assertSame(['@id' => '1', 'name' => 'Привет, мир! 😀'], $records[0]);
    }

    #[Test]
    public function supportsMapperCallback(): void
    {
        $xml = '<items><item id="1">A</item><item id="2">B</item></items>';
        $decoder = new XmlStreamDecoder('item');

        $result = iterator_to_array($decoder->decode(
            [$xml],
            null,
            static fn (array $value, int $index): string => $index . ':' . $value['@id'] . ':' . $value['#text'],
        ));

        self::assertSame(['0:1:A', '1:2:B'], $result);
    }

    #[Test]
    public function denormalizesRecordsIntoDto(): void
    {
        $xml = '<items><item id="7"><name>One</name></item><item id="8"><name>Two</name></item></items>';
        $decoder = new XmlStreamDecoder(recordElement: 'item');

        $items = iterator_to_array($decoder->decodeInto(str_split($xml), StreamXmlItemDto::class));

        self::assertCount(2, $items);
        $first = $items[0];
        $second = $items[1];
        self::assertInstanceOf(StreamXmlItemDto::class, $first);
        self::assertInstanceOf(StreamXmlItemDto::class, $second);
        self::assertSame(7, $first->id);
        self::assertSame('One', $first->name);
        self::assertSame(8, $second->id);
        self::assertSame('Two', $second->name);
    }

    #[Test]
    public function reportsMappingErrorsWithElementIndex(): void
    {
        $decoder = new XmlStreamDecoder('item');

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('XML element #1');

        iterator_to_array($decoder->decodeInto(
            '<items><item id="1"><name>A</name></item><item id="bad"><name>B</name></item></items>',
            StreamXmlItemDto::class,
        ));
    }

    #[Test]
    public function worksWithResourceAndPsr7Stream(): void
    {
        $xml = '<items><item id="1"><name>A</name></item><item id="2"><name>B</name></item></items>';
        $decoder = new XmlStreamDecoder('item');

        $resource = fopen('php://memory', 'r+');
        self::assertIsResource($resource);
        fwrite($resource, $xml);
        rewind($resource);

        try {
            $fromResource = iterator_to_array($decoder->decode($resource));
        } finally {
            fclose($resource);
        }

        $fromStream = iterator_to_array($decoder->decode(new Stream($xml)));

        self::assertSame(
            [['@id' => '1', 'name' => 'A'], ['@id' => '2', 'name' => 'B']],
            array_values($fromResource),
        );
        self::assertSame(
            [['@id' => '1', 'name' => 'A'], ['@id' => '2', 'name' => 'B']],
            array_values($fromStream),
        );
    }

    #[Test]
    public function rejectsEmptyAndWhitespaceOnlyXml(): void
    {
        $decoder = new XmlStreamDecoder('item');

        foreach ([[], ['   ', "\n\t"]] as $chunks) {
            try {
                iterator_to_array($decoder->decode($chunks));
                self::fail('Expected empty XML exception');
            } catch (MalformedPayloadException $exception) {
                self::assertStringContainsString('must not be empty', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function rejectsMalformedXmlWithLineAndColumnContext(): void
    {
        $decoder = new XmlStreamDecoder('item');

        try {
            iterator_to_array($decoder->decode("<items>\n<item>oops</items>"));
            self::fail('Expected malformed XML exception');
        } catch (MalformedPayloadException $exception) {
            self::assertStringContainsString('Malformed XML stream', $exception->getMessage());
            self::assertStringContainsString('line 2', $exception->getMessage());
            self::assertStringContainsString('column', $exception->getMessage());
        }

        try {
            iterator_to_array($decoder->decode(['<items><item>']));
            self::fail('Expected truncated XML exception');
        } catch (MalformedPayloadException $exception) {
            self::assertStringContainsString('line 1', $exception->getMessage());
        }

        try {
            iterator_to_array($decoder->decode(['<items><item>&undefined;</item></items>']));
            self::fail('Expected undefined entity exception');
        } catch (MalformedPayloadException $exception) {
            self::assertStringContainsString('column', $exception->getMessage());
        }
    }

    #[Test]
    public function rejectsDoctypeAndEntityDeclarationsEvenWhenSplitAcrossChunks(): void
    {
        $decoder = new XmlStreamDecoder('item');

        $inputs = [
            ['<!DOCTYPE root [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><root>&xxe;</root>'],
            ['<root>', '<!DOC', 'TYPE root><x/></root>'],
            ['<!doctype root><root/>'],
            ['<root>', '<!ENT', 'ITY x "y"><x/></root>'],
            ['<!ENTITY x "y"><root/>'],
        ];

        foreach ($inputs as $chunks) {
            try {
                iterator_to_array($decoder->decode($chunks));
                self::fail('Expected DOCTYPE/ENTITY rejection');
            } catch (MalformedPayloadException $exception) {
                self::assertStringContainsString('DOCTYPE and ENTITY', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function enforcesMaximumElementSizeAndIgnoresTextOutsideRecords(): void
    {
        $decoder = new XmlStreamDecoder('item', maxElementBytes: 24);

        try {
            iterator_to_array($decoder->decode([
                '<items><item id="1"><name>',
                str_repeat('x', 100),
                '</name></item></items>',
            ]));
            self::fail('Expected size limit exception');
        } catch (MalformedPayloadException $exception) {
            self::assertStringContainsString('maximum size of 24 bytes', $exception->getMessage());
            self::assertStringContainsString('line 1', $exception->getMessage());
            self::assertStringContainsString('column', $exception->getMessage());
        }

        $largeOutside = '<items>' . str_repeat(' ', 5000) . '<item id="1"><name>A</name></item></items>';
        $records = iterator_to_array($decoder->decode(str_split($largeOutside)));

        self::assertSame([['@id' => '1', 'name' => 'A']], array_values($records));
    }

    #[Test]
    public function rejectsInvalidSourceChunksAndOptions(): void
    {
        $decoder = new XmlStreamDecoder();

        self::assertInstanceOf(StreamDecoderInterface::class, $decoder);

        try {
            iterator_to_array($decoder->decode(123));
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
            new XmlStreamDecoder('');
            self::fail('Expected invalid element name exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);

        new XmlStreamDecoder('item', 0);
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
     * @return Generator<int, mixed>
     */
    private function invalidChunks(): Generator
    {
        yield '<root/>';
        yield 42;
    }
}
