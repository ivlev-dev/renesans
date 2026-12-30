<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Serializer\Exception\MalformedPayloadException;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\JsonDecoder;
use Renesans\Serializer\JsonEncoder;
use Renesans\Serializer\XmlDecoder;
use Renesans\Serializer\XmlEncoder;

final class EncoderDecoderTest extends TestCase
{
    #[Test]
    public function jsonDecoderDecodesObjectsAndLists(): void
    {
        $decoder = new JsonDecoder();

        self::assertSame(['a' => 1, 'b' => [true, null]], $decoder->decodeArray('{"a":1,"b":[true,null]}'));
        self::assertSame([], $decoder->decodeArray('[]'));
    }

    #[Test]
    public function jsonDecoderRejectsMalformedJson(): void
    {
        $decoder = new JsonDecoder();

        $this->expectException(MalformedPayloadException::class);

        $decoder->decodeArray('{"a":');
    }

    #[Test]
    public function jsonDecoderRejectsNonArrayJson(): void
    {
        $decoder = new JsonDecoder();

        $this->expectException(MalformedPayloadException::class);

        $decoder->decodeArray('42');
    }

    #[Test]
    public function jsonEncoderKeepsUnicodeAndSlashes(): void
    {
        $encoder = new JsonEncoder();

        self::assertSame('{"url":"https://example.com/путь","name":"Привет"}', $encoder->encodeArray([
            'url' => 'https://example.com/путь',
            'name' => 'Привет',
        ]));
    }

    #[Test]
    public function jsonEncoderWrapsEncodeErrors(): void
    {
        $encoder = new JsonEncoder();

        $this->expectException(MappingException::class);

        $encoder->encodeArray(['bad' => "\xB1\x31"]);
    }

    #[Test]
    public function xmlDecoderBuildsCanonicalArray(): void
    {
        $decoder = new XmlDecoder();
        $decoded = $decoder->decode(
            '<user id="7"><name>Alice</name><tags><tag>a</tag><tag>b</tag></tags></user>',
        );

        self::assertSame([
            '@id' => '7',
            'name' => 'Alice',
            'tags' => ['tag' => ['a', 'b']],
        ], $decoded);
    }

    #[Test]
    public function xmlDecoderHandlesAttributesTextAndEmptyElements(): void
    {
        $decoder = new XmlDecoder();

        self::assertSame(
            ['@id' => '1', '#text' => 'hello'],
            $decoder->decode('<root id="1"> hello </root>'),
        );
        self::assertSame(['#text' => 'plain'], $decoder->decode('<root>plain</root>'));
        self::assertSame(
            ['x' => '', 'y' => ['@a' => '1'], 'z' => ['1', '2']],
            $decoder->decode('<root><x/><y a="1"/><z>1</z><z>2</z></root>'),
        );
    }

    #[Test]
    public function xmlDecoderSkipsWhitespaceCommentsAndDecodesCdataAndEntities(): void
    {
        $decoder = new XmlDecoder();
        $decoded = $decoder->decode(
            '<?xml version="1.0"?><root><!-- comment --><empty>   </empty>'
            . '<cdata><![CDATA[x & y]]></cdata><entities>&#65;&amp;&lt;</entities></root>',
        );

        self::assertSame([
            'empty' => '',
            'cdata' => 'x & y',
            'entities' => 'A&<',
        ], $decoded);
    }

    #[Test]
    public function xmlDecoderRejectsMalformedAndEmptyAndDangerousXml(): void
    {
        $decoder = new XmlDecoder();

        foreach (['', '   ', '<root>', '<!DOCTYPE r><r/>', '<!ENTITY e "x"><r/>'] as $payload) {
            try {
                $decoder->decode($payload);
                self::fail('Expected MalformedPayloadException for payload: ' . $payload);
            } catch (MalformedPayloadException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function xmlEncoderProducesDeclarationAndEscapesValues(): void
    {
        $encoder = new XmlEncoder();
        $xml = $encoder->encode([
            '@id' => '7',
            'name' => 'Alice & <Bob>',
            'tag' => ['a', 'b'],
        ], 'user');

        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        self::assertStringContainsString('<user id="7">', $xml);
        self::assertStringContainsString('<name>Alice &amp; &lt;Bob&gt;</name>', $xml);
        self::assertStringContainsString('<tag>a</tag><tag>b</tag>', $xml);

        $decoded = (new XmlDecoder())->decode($xml);
        self::assertSame([
            '@id' => '7',
            'name' => 'Alice & <Bob>',
            'tag' => ['a', 'b'],
        ], $decoded);
    }

    #[Test]
    public function xmlEncoderEncodesNestedAssociativeArraysAndText(): void
    {
        $encoder = new XmlEncoder();
        $xml = $encoder->encode([
            'wrapper' => ['item' => ['a', 'b']],
            '#text' => 'tail',
        ]);

        $decoded = (new XmlDecoder())->decode($xml);
        self::assertSame([
            'wrapper' => ['item' => ['a', 'b']],
            '#text' => 'tail',
        ], $decoded);
    }

    #[Test]
    public function xmlDecoderCanBeReusedAfterMalformedPayload(): void
    {
        $decoder = new XmlDecoder();

        try {
            $decoder->decode('<root>');
            self::fail('Expected MalformedPayloadException');
        } catch (MalformedPayloadException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }

        self::assertSame(['a' => '1'], $decoder->decode('<root><a>1</a></root>'));
    }

    #[Test]
    public function xmlEncoderPreservesEmptyElementShapes(): void
    {
        $encoder = new XmlEncoder();
        $xml = $encoder->encode([
            'list' => [],
            'attr' => ['@x' => '1'],
            'text' => '',
            'nul' => null,
        ], 'root');

        self::assertSame(
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<root><attr x=\"1\"/><text></text><nul/></root>\n",
            $xml,
        );
    }

    #[Test]
    public function xmlEncoderRejectsControlCharactersAndInvalidUtf8(): void
    {
        $encoder = new XmlEncoder();
        $invalidValues = [
            "a\x00b",
            "a\x08b",
            "a\x0Bb",
            "a\x1Fb",
            "\xB1\x31",
            "\xEF\xBF\xBE",
        ];

        foreach ($invalidValues as $invalid) {
            try {
                $encoder->encode(['value' => $invalid]);
                self::fail('Expected MappingException for text value');
            } catch (MappingException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }

            try {
                $encoder->encode(['@attr' => $invalid]);
                self::fail('Expected MappingException for attribute value');
            } catch (MappingException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }

        $valid = "line1\nline2\tindent\nПривет";
        $attr = 'attr-value Привет';
        $xml = $encoder->encode(['value' => $valid, '@attr' => $attr]);
        self::assertStringContainsString($valid, $xml);
        self::assertSame(['@attr' => $attr, 'value' => $valid], (new XmlDecoder())->decode($xml));
    }

    #[Test]
    public function xmlEncoderWrapsInvalidRootName(): void
    {
        $encoder = new XmlEncoder();

        $this->expectException(MappingException::class);

        $encoder->encode(['a' => 'b'], '');
    }

    #[Test]
    public function exceptionsExposeExpectedHierarchy(): void
    {
        $mapping = new MappingException('m');
        $malformed = new MalformedPayloadException('p');
        $unsupported = new \Renesans\Serializer\Exception\UnsupportedMediaTypeException('text/plain');

        self::assertInstanceOf(\RuntimeException::class, $mapping);
        self::assertInstanceOf(\RuntimeException::class, $malformed);
        self::assertInstanceOf(\RuntimeException::class, $unsupported);
        self::assertSame('text/plain', $unsupported->getContentType());
        self::assertStringContainsString('text/plain', $unsupported->getMessage());
    }
}
