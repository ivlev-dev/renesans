<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Security\ForwardedElement;
use Renesans\Security\ForwardedHeader;
use Renesans\Security\ForwardedHeaderException;

final class ForwardedHeaderTest extends TestCase
{
    public function testParsesSingleElementWithAllParameters(): void
    {
        $elements = ForwardedHeader::parse('for=192.0.2.60;proto=https;host=example.com;by=203.0.113.43');

        self::assertCount(1, $elements);
        $element = $elements[0];
        self::assertSame('192.0.2.60', $element->for);
        self::assertSame('203.0.113.43', $element->by);
        self::assertSame('https', $element->proto);
        self::assertSame('example.com', $element->host);
        self::assertSame('192.0.2.60', $element->forIp());
        self::assertNull($element->forPort());
        self::assertSame('203.0.113.43', $element->byIp());
        self::assertNull($element->byPort());
    }

    public function testParsesMultipleElementsAndPorts(): void
    {
        $elements = ForwardedHeader::parse(
            'for=192.0.2.43, for="[2001:db8:cafe::17]:4711";proto=HTTPS;host="example.org:8443", for=unknown;by=_hidden',
        );

        self::assertCount(3, $elements);
        self::assertSame('192.0.2.43', $elements[0]->forIp());

        self::assertSame('[2001:db8:cafe::17]:4711', $elements[1]->for);
        self::assertSame('2001:db8:cafe::17', $elements[1]->forIp());
        self::assertSame(4711, $elements[1]->forPort());
        self::assertSame('https', $elements[1]->proto);
        self::assertSame('example.org:8443', $elements[1]->host);

        self::assertSame('unknown', $elements[2]->for);
        self::assertNull($elements[2]->forIp());
        self::assertSame('_hidden', $elements[2]->by);
        self::assertNull($elements[2]->byIp());
        self::assertNull($elements[2]->byPort());
    }

    public function testParsesQuotedAndEscapedValues(): void
    {
        $elements = ForwardedHeader::parse('for="192.0.2.1:8080";by="203.0.113.2";proto="https";host="example.com";ext="a,b;c\"d\\e"');

        self::assertCount(1, $elements);
        self::assertSame('192.0.2.1:8080', $elements[0]->for);
        self::assertSame('192.0.2.1', $elements[0]->forIp());
        self::assertSame(8080, $elements[0]->forPort());
        self::assertSame('203.0.113.2', $elements[0]->byIp());
        self::assertSame('https', $elements[0]->proto);
        self::assertSame('example.com', $elements[0]->host);
    }

    public function testParsesBareIpv6AndIpv4Port(): void
    {
        $elements = ForwardedHeader::parse('for=2001:db8::1, for="192.0.2.5:9000", for="[::1]"');

        self::assertSame('2001:db8::1', $elements[0]->forIp());
        self::assertNull($elements[0]->forPort());
        self::assertSame('192.0.2.5', $elements[1]->forIp());
        self::assertSame(9000, $elements[1]->forPort());
        self::assertSame('::1', $elements[2]->forIp());
        self::assertNull($elements[2]->forPort());
    }

    public function testEmptyHeaderReturnsEmptyList(): void
    {
        self::assertSame([], ForwardedHeader::parse(''));
        self::assertSame([], ForwardedHeader::parse("   \t "));
        self::assertSame([], ForwardedHeader::tryParse('') ?? []);
    }

    public function testRejectsMalformedHeaders(): void
    {
        $headers = [
            'for=',
            'for',
            '=192.0.2.1',
            'for=192.0.2.1;',
            ';for=192.0.2.1',
            'for=192.0.2.1,',
            ',for=192.0.2.1',
            'for=192.0.2.1;for=192.0.2.2',
            'for=not-an-ip',
            'for=192.0.2.1:99999',
            'for=[2001:db8::1',
            'for=[not-ipv6]',
            'for=192.0.2.1;proto=ht/tp',
            'for=192.0.2.1;host=bad host',
            'for="192.0.2.1',
            'for="192.0.2.1"extra',
            'for=192.0.2.1;foo="unterminated',
            "for=192.0.2.1\r\nX-Evil: 1",
            "for=192.0.2.1\0",
            'bad name=value',
            'for=192.0.2.1;foo="bad\\"',
        ];

        foreach ($headers as $header) {
            self::assertNull(ForwardedHeader::tryParse($header), 'Expected null for ' . $header);

            try {
                ForwardedHeader::parse($header);
                self::fail('Expected exception for ' . $header);
            } catch (ForwardedHeaderException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testElementConstructorValidatesValues(): void
    {
        $element = new ForwardedElement('192.0.2.1', null, 'HTTP', 'Example.COM:8443');

        self::assertSame('192.0.2.1', $element->forIp());
        self::assertSame('http', $element->proto);
        self::assertSame('example.com:8443', $element->host);

        $this->expectException(ForwardedHeaderException::class);
        new ForwardedElement('not-an-ip');
    }

    public function testElementRejectsInvalidProtoAndHost(): void
    {
        foreach ([
            [null, null, 'bad proto', null],
            [null, null, null, 'bad host'],
            [null, null, null, "example.com\r\n"],
        ] as $args) {
            try {
                new ForwardedElement(...$args);
                self::fail('Expected exception');
            } catch (ForwardedHeaderException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
