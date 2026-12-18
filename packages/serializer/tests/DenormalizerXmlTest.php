<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Serializer\Denormalizer;
use Renesans\Serializer\Exception\MalformedPayloadException;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\Tests\Fixtures\PriorityEnum;
use Renesans\Serializer\Tests\Fixtures\StatusEnum;
use Renesans\Serializer\Tests\Fixtures\TagDto;
use Renesans\Serializer\Tests\Fixtures\XmlNoteDto;
use Renesans\Serializer\Tests\Fixtures\XmlOrderDto;
use Renesans\Serializer\Tests\Fixtures\XmlUserDto;

final class DenormalizerXmlTest extends TestCase
{
    #[Test]
    public function mapsXmlAttributesElementsAndNestedCollections(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<user id="7" lang="fr">
    <name>Alice</name>
    <tags>
        <tag><name>vip</name><weight>3</weight></tag>
        <tag><name>new</name></tag>
    </tags>
    <status>active</status>
    <createdAt>2024-05-06</createdAt>
</user>
XML;

        $denormalizer = new Denormalizer();
        $user = $denormalizer->denormalizeXml($xml, XmlUserDto::class);

        self::assertInstanceOf(XmlUserDto::class, $user);
        self::assertSame(7, $user->id);
        self::assertSame('fr', $user->language);
        self::assertSame('Alice', $user->name);
        self::assertCount(2, $user->tags);
        self::assertInstanceOf(TagDto::class, $user->tags[0]);
        self::assertSame('vip', $user->tags[0]->name);
        self::assertSame(3, $user->tags[0]->weight);
        self::assertSame('new', $user->tags[1]->name);
        self::assertNull($user->tags[1]->weight);
        self::assertSame(StatusEnum::Active, $user->status);
        self::assertInstanceOf(DateTimeImmutable::class, $user->createdAt);
        self::assertSame('2024-05-06', $user->createdAt->format('Y-m-d'));
    }

    #[Test]
    public function mapsXmlListsWithAndWithoutWrapperIncludingSingleItem(): void
    {
        $denormalizer = new Denormalizer();

        $order = $denormalizer->denormalizeXml(
            '<order id="9"><item>a</item><item>b</item><links><link>https://a</link><link>https://b</link></links><priority>10</priority></order>',
            XmlOrderDto::class,
        );

        self::assertInstanceOf(XmlOrderDto::class, $order);
        self::assertSame(9, $order->id);
        self::assertSame(['a', 'b'], $order->items);
        self::assertSame(['https://a', 'https://b'], $order->links);
        self::assertSame(PriorityEnum::High, $order->priority);

        $single = $denormalizer->denormalizeXml(
            '<order id="1"><item>only</item><links><link>one</link></links></order>',
            XmlOrderDto::class,
        );

        self::assertInstanceOf(XmlOrderDto::class, $single);
        self::assertSame(['only'], $single->items);
        self::assertSame(['one'], $single->links);
    }

    #[Test]
    public function mapsXmlValueWithAndWithoutAttributesAndEscaping(): void
    {
        $denormalizer = new Denormalizer();

        $note = $denormalizer->denormalizeXml(
            '<note language="en">Hello &amp; &lt;world&gt;</note>',
            XmlNoteDto::class,
        );

        self::assertInstanceOf(XmlNoteDto::class, $note);
        self::assertSame('en', $note->language);
        self::assertSame('Hello & <world>', $note->text);

        $plain = $denormalizer->denormalizeXml('<note>Plain text</note>', XmlNoteDto::class);

        self::assertInstanceOf(XmlNoteDto::class, $plain);
        self::assertNull($plain->language);
        self::assertSame('Plain text', $plain->text);
    }

    #[Test]
    public function reportsNestedXmlPathOnTypeMismatch(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('tags[0].weight');

        $denormalizer->denormalizeXml(
            '<user id="1"><name>A</name><tags><tag><name>ok</name><weight>bad</weight></tag></tags></user>',
            XmlUserDto::class,
        );
    }

    #[Test]
    public function rejectsInvalidXmlAttributeValueWithPath(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('id');

        $denormalizer->denormalizeXml('<order id="not-int"><item>a</item></order>', XmlOrderDto::class);
    }

    #[Test]
    public function rejectsDoctypeAndEntityDeclarations(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MalformedPayloadException::class);

        $denormalizer->denormalizeXml(
            '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><note>&xxe;</note>',
            XmlNoteDto::class,
        );
    }

    #[Test]
    public function rejectsDoctypeCaseInsensitively(): void
    {
        $decoder = new \Renesans\Serializer\XmlDecoder();

        $this->expectException(MalformedPayloadException::class);

        $decoder->decode('<!doctype root><root/>');
    }

    #[Test]
    public function rejectsEntityDeclaration(): void
    {
        $decoder = new \Renesans\Serializer\XmlDecoder();

        $this->expectException(MalformedPayloadException::class);

        $decoder->decode('<!ENTITY x "y"><root/>');
    }

    #[Test]
    public function rejectsMalformedXml(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MalformedPayloadException::class);

        $denormalizer->denormalizeXml('<user><name>Alice</user>', XmlUserDto::class);
    }

    #[Test]
    public function rejectsEmptyXml(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MalformedPayloadException::class);

        $denormalizer->denormalizeXml('   ', XmlUserDto::class);
    }
}
