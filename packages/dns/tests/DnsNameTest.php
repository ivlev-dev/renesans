<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Dns\DnsName;
use Renesans\Dns\Exception\FormatException;

require_once __DIR__ . '/DnsTestCase.php';

final class DnsNameTest extends DnsTestCase
{
    #[Test]
    public function parsesNameAndNormalizesTrailingDot(): void
    {
        $name = new DnsName('www.Example.COM.');

        $this->assertSame(['www', 'Example', 'COM'], $name->getLabels());
        $this->assertSame('www.Example.COM', $name->getName());
        $this->assertSame('www.Example.COM.', $name->toString());
        $this->assertSame('www.Example.COM.', (string) $name);
        $this->assertFalse($name->isRoot());
        $this->assertSame($name->getLabels(), DnsName::fromString('www.Example.COM')->getLabels());
    }

    #[Test]
    public function rootNameRepresentations(): void
    {
        foreach (['', '.'] as $input) {
            $root = new DnsName($input);
            $this->assertTrue($root->isRoot());
            $this->assertSame('', $root->getName());
            $this->assertSame('.', $root->toString());
            $this->assertSame('.', (string) $root);
            $this->assertSame([], $root->getLabels());
            $this->assertSame("\x00", $root->toWire());
        }

        $this->assertTrue((new DnsName(''))->equals('.'));
        $this->assertTrue((new DnsName('.'))->equals(''));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNames(): iterable
    {
        yield 'empty label in middle' => ['a..b'];
        yield 'empty label at start' => ['.example.com'];
        yield 'double trailing dot' => ['example.com..'];
        yield 'only two dots' => ['..'];
        yield 'label too long' => [\str_repeat('a', 64) . '.com'];
        yield 'name too long' => [\str_repeat('a', 63) . '.' . \str_repeat('b', 63) . '.' . \str_repeat('c', 63) . '.' . \str_repeat('d', 63) . '.com'];
    }

    #[Test]
    #[DataProvider('invalidNames')]
    public function rejectsInvalidNames(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DnsName($input);
    }

    #[Test]
    public function acceptsMaximumLengthName(): void
    {
        $label63 = \str_repeat('a', 63);
        $name = new DnsName($label63 . '.' . $label63 . '.' . $label63 . '.' . \str_repeat('b', 61));

        $this->assertSame(255, \strlen($name->toWire()));
        $this->assertCount(4, $name->getLabels());
    }

    #[Test]
    public function equalsIsCaseInsensitive(): void
    {
        $name = new DnsName('WWW.Example.com');

        $this->assertTrue($name->equals('www.example.COM'));
        $this->assertTrue($name->equals(new DnsName('www.example.com.')));
        $this->assertFalse($name->equals('www.example.org'));
        $this->assertFalse($name->equals('www.example.com.extra'));
        $this->assertFalse($name->equals('bad..name'));
    }

    #[Test]
    public function toWireAndFromWireRoundtrip(): void
    {
        $texts = ['www.example.com', 'example.com', 'sub.deep.example.com', '.'];

        foreach ($texts as $text) {
            $name = new DnsName($text);
            $wire = $name->toWire();
            $offset = 0;
            $decoded = DnsName::fromWire($wire, $offset);

            $this->assertSame($offset, \strlen($wire));
            $this->assertTrue($decoded->equals($name));
            $this->assertSame($name->getLabels(), $decoded->getLabels());
        }
    }

    #[Test]
    public function fromWireFollowsCompressionPointers(): void
    {
        $data = "\x07example\x03com\x00" . "\x03www" . "\xC0\x00";

        $offset = 13;
        $name = DnsName::fromWire($data, $offset);

        $this->assertSame(\strlen($data), $offset);
        $this->assertSame('www.example.com', $name->getName());

        $data2 = "\x07example\x03com\x00" . "\xC0\x00" . "\x03api\xC0\x00";
        $offset = 15;
        $name2 = DnsName::fromWire($data2, $offset);
        $this->assertSame(\strlen($data2), $offset);
        $this->assertSame('api.example.com', $name2->getName());
    }

    #[Test]
    public function fromWireCachedReusesSuffixAndCombinesPrefixLabels(): void
    {
        $data = "\x07example\x03com\x00" . "\x03www\xC0\x00" . "\x03api\xC0\x00" . "\xC0\x00";
        $cache = [];
        $offset = 0;
        $first = DnsName::fromWireCached($data, $offset, $cache);
        $this->assertSame('example.com', $first->getName());
        $this->assertSame(13, $offset);
        $this->assertArrayHasKey(0, $cache);

        $offset = 13;
        $second = DnsName::fromWireCached($data, $offset, $cache);
        $this->assertSame('www.example.com', $second->getName());
        $this->assertSame(19, $offset);

        $offset = 19;
        $third = DnsName::fromWireCached($data, $offset, $cache);
        $this->assertSame('api.example.com', $third->getName());
        $this->assertSame(25, $offset);

        $offset = 25;
        $fourth = DnsName::fromWireCached($data, $offset, $cache);
        $this->assertSame($first, $fourth);
        $this->assertSame(27, $offset);
    }

    #[Test]
    public function fromWireCachedRejectsExpandedNameLongerThan255Bytes(): void
    {
        $label63 = \str_repeat('a', 63);
        $wire = '';

        foreach ([$label63, $label63, $label63, \str_repeat('b', 61)] as $label) {
            $wire .= \chr(\strlen($label)) . $label;
        }

        $data = $wire . "\x00" . "\x01c\xC0\x00";
        $cache = [];
        $offset = 0;
        DnsName::fromWireCached($data, $offset, $cache);
        $offset = \strlen($wire) + 1;

        $this->expectException(FormatException::class);
        DnsName::fromWireCached($data, $offset, $cache);
    }

    #[Test]
    public function fromWireCachedHonorsJumpLimit(): void
    {
        $data = "\x07example\x03com\x00" . "\xC0\x00";
        $cache = [];
        $offset = 13;

        $this->expectException(FormatException::class);
        DnsName::fromWireCached($data, $offset, $cache, 0);
    }

    #[Test]
    public function fromWireSupportsPointerChains(): void
    {
        $data = "\x03com\x00" . "\x07example\xC0\x00" . "\x03www\xC0\x05";
        $offset = 15;
        $name = DnsName::fromWire($data, $offset);

        $this->assertSame(\strlen($data), $offset);
        $this->assertSame('www.example.com', $name->getName());
    }

    #[Test]
    public function fromWireRejectsSelfPointerLoop(): void
    {
        $data = "\xC0\x00";

        $this->expectException(FormatException::class);
        $offset = 0;
        DnsName::fromWire($data, $offset);
    }

    #[Test]
    public function fromWireRejectsTwoNodePointerLoop(): void
    {
        $data = "\xC0\x02\xC0\x00";

        $this->expectException(FormatException::class);
        $offset = 0;
        DnsName::fromWire($data, $offset);
    }

    #[Test]
    public function fromWireRejectsForwardPointerToTruncatedName(): void
    {
        $data = "\xC0\x04\x00";

        $this->expectException(FormatException::class);
        $offset = 0;
        DnsName::fromWire($data, $offset);
    }

    #[Test]
    public function fromWireRejectsOutOfBoundsPointer(): void
    {
        $data = "\xC0\x10\x00";

        $this->expectException(FormatException::class);
        $offset = 0;
        DnsName::fromWire($data, $offset);
    }

    #[Test]
    public function fromWireRejectsTruncatedPointer(): void
    {
        $data = "\xC0";

        $this->expectException(FormatException::class);
        $offset = 0;
        DnsName::fromWire($data, $offset);
    }

    #[Test]
    public function fromWireRejectsTruncatedLabel(): void
    {
        $data = "\x05abc";

        $this->expectException(FormatException::class);
        $offset = 0;
        DnsName::fromWire($data, $offset);
    }

    #[Test]
    public function fromWireRejectsReservedLabelPrefix(): void
    {
        $data = "\x40abc\x00";

        $this->expectException(FormatException::class);
        $offset = 0;
        DnsName::fromWire($data, $offset);
    }

    #[Test]
    public function fromWireRejectsInvalidOffset(): void
    {
        $this->expectException(FormatException::class);
        $offset = 5;
        DnsName::fromWire("\x00", $offset);
    }

    #[Test]
    public function fromWireEnforcesJumpLimit(): void
    {
        $data = "\x01a\xC0\x00";

        $this->expectException(FormatException::class);
        $offset = 0;
        DnsName::fromWire($data, $offset, 1);
    }

    #[Test]
    public function fromWireRejectsLabelContainingDot(): void
    {
        $data = "\x03a.b\x00";

        $this->expectException(FormatException::class);
        $offset = 0;
        DnsName::fromWire($data, $offset);
    }

    #[Test]
    public function fromWireRejectsExpandedNameLongerThan255Bytes(): void
    {
        $label = \str_repeat('a', 63);
        $base = "\x3F" . $label . "\x3F" . $label . "\x3F" . $label . "\x3F" . $label . "\x00";
        $data = $base . "\xC0\x00";

        $this->assertGreaterThan(255, \strlen($base));

        $this->expectException(FormatException::class);
        $offset = \strlen($base);
        DnsName::fromWire($data, $offset);
    }
}
