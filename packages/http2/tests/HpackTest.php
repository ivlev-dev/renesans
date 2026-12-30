<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Hpack\HpackInteger;

final class HpackTest extends TestCase
{
    #[Test]
    public function encodesStaticTableHeadersAsIndexed(): void
    {
        $encoder = new HpackEncoder();
        self::assertSame("\x82", $encoder->encode([[':method', 'GET']]));
        self::assertSame("\x84", $encoder->encode([[':path', '/']]));
        self::assertSame("\x87", $encoder->encode([[':scheme', 'https']]));
        self::assertSame("\x88", $encoder->encode([[':status', '200']]));
        self::assertSame("\x89", $encoder->encode([[':status', '204']]));
        self::assertSame('', $encoder->encode([]));
        self::assertSame(0, $encoder->getTableSize());
    }

    #[Test]
    public function encodesStaticNameWithLiteralValueUsingIncrementalIndexing(): void
    {
        $encoder = new HpackEncoder();
        $encoded = $encoder->encode([['cache-control', 'no-cache']]);
        self::assertStringStartsWith("\x58", $encoded);
        self::assertSame([['cache-control', 'no-cache']], (new HpackDecoder())->decode($encoded));
        self::assertSame([['cache-control', 'no-cache']], $encoder->getDynamicTable());
        self::assertSame(strlen('cache-control') + strlen('no-cache') + 32, $encoder->getTableSize());
    }

    #[Test]
    public function rejectsNegativeMaxTableSizeInEncoder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HpackEncoder(-1);
    }

    #[Test]
    public function rejectsNegativeMaxTableSizeInDecoder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HpackDecoder(-1);
    }

    #[Test]
    public function encoderDoesNotLowercaseNames(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();
        $headers = [['X-Custom-Header', 'Some Value']];
        self::assertSame($headers, $decoder->decode($encoder->encode($headers)));
    }

    #[Test]
    public function neverIndexedHeadersAreNotAddedToDynamicTable(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();
        $headers = [
            ['authorization', 'Bearer secret-token'],
            ['proxy-authorization', 'Basic abc'],
            ['cookie', 'session=123; theme=dark'],
        ];
        $encoded = $encoder->encode($headers);
        self::assertSame($headers, $decoder->decode($encoded));
        self::assertSame([], $encoder->getDynamicTable());
        self::assertSame([], $decoder->getDynamicTable());
        self::assertSame(0, $encoder->getTableSize());
        self::assertSame(0x10, ord($encoded[0]) & 0xF0);
        self::assertNotSame(0, ord($encoded[0]) & 0x10);
    }

    #[Test]
    public function sensitiveHeaderValuesAreNotStoredInStaticStringCache(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();
        $secrets = [
            'authorization' => 'Bearer cache-secret-token-9f3a',
            'proxy-authorization' => 'Basic cache-secret-proxy-7c2b',
            'cookie' => 'session=cache-secret-cookie-5d1e',
            'set-cookie' => 'session=cache-secret-setcookie-4a8f; Path=/',
        ];

        foreach ($secrets as $name => $value) {
            $encoded = $encoder->encodeHeader($name, $value);
            self::assertSame([[$name, $value]], $decoder->decode($encoded));
        }

        $property = new \ReflectionProperty(HpackEncoder::class, 'stringCache');
        /** @var array<string, string> $cache */
        $cache = $property->getValue(null);

        foreach ($secrets as $value) {
            self::assertArrayNotHasKey($value, $cache);
        }

        $publicValue = 'cache-public-value-123';
        $encoder->encodeHeader('x-public', $publicValue);
        /** @var array<string, string> $cache */
        $cache = $property->getValue(null);
        self::assertArrayHasKey($publicValue, $cache);
    }

    #[Test]
    public function setCookieIsIndexed(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();
        $headers = [['set-cookie', 'a=b; Path=/']];
        $encoded = $encoder->encode($headers);
        self::assertSame($headers, $decoder->decode($encoded));
        self::assertSame($headers, $encoder->getDynamicTable());
        self::assertSame($headers, $decoder->getDynamicTable());
    }

    #[Test]
    public function reusesExactDynamicMatchAndNameMatch(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();
        $first = [['x-token', 'abc']];
        $block1 = $encoder->encode($first);
        self::assertSame($first, $decoder->decode($block1));
        self::assertSame("\xbe", $encoder->encode($first));
        self::assertSame($first, $decoder->decode("\xbe"));

        $second = [['x-token', 'def']];
        $block3 = $encoder->encode($second);
        self::assertSame(0x7E, ord($block3[0]));
        self::assertSame($second, $decoder->decode($block3));
        self::assertSame([['x-token', 'def'], ['x-token', 'abc']], $encoder->getDynamicTable());
        self::assertSame($encoder->getDynamicTable(), $decoder->getDynamicTable());
        self::assertSame($encoder->getTableSize(), $decoder->getTableSize());
    }

    #[Test]
    public function dynamicTableEvictsOldestEntries(): void
    {
        $encoder = new HpackEncoder(64);
        $decoder = new HpackDecoder(64);
        $headers = [['a', 'b']];
        $block = $encoder->encode($headers);
        self::assertSame($headers, $decoder->decode($block));
        self::assertSame(34, $encoder->getTableSize());
        self::assertSame([['a', 'b']], $encoder->getDynamicTable());
        self::assertSame($encoder->getDynamicTable(), $decoder->getDynamicTable());

        $headers2 = [['c', 'd']];
        $block2 = $encoder->encode($headers2);
        self::assertSame($headers2, $decoder->decode($block2));
        self::assertSame([['c', 'd']], $encoder->getDynamicTable());
        self::assertSame([['c', 'd']], $decoder->getDynamicTable());
        self::assertSame(34, $encoder->getTableSize());
    }

    #[Test]
    public function entryLargerThanMaxTableSizeClearsTable(): void
    {
        $encoder = new HpackEncoder(40);
        $decoder = new HpackDecoder(40);
        $small = [['aa', 'bb']];
        self::assertSame($small, $decoder->decode($encoder->encode($small)));
        self::assertSame([['aa', 'bb']], $encoder->getDynamicTable());

        $large = [['long-header-name', 'long-header-value']];
        $block = $encoder->encode($large);
        self::assertSame($large, $decoder->decode($block));
        self::assertSame([], $encoder->getDynamicTable());
        self::assertSame([], $decoder->getDynamicTable());
        self::assertSame(0, $encoder->getTableSize());
        self::assertSame(0, $decoder->getTableSize());
    }

    #[Test]
    public function entryExactlyFittingMaxTableSizeIsKept(): void
    {
        $headers = [['name', 'value']];
        $size = strlen('name') + strlen('value') + 32;
        $encoder = new HpackEncoder($size);
        $decoder = new HpackDecoder($size);
        self::assertSame($headers, $decoder->decode($encoder->encode($headers)));
        self::assertSame($headers, $encoder->getDynamicTable());
        self::assertSame($size, $encoder->getTableSize());
        self::assertSame($encoder->getDynamicTable(), $decoder->getDynamicTable());
    }

    #[Test]
    public function encoderEmitsSizeUpdateWhenConstructedWithCustomTableSize(): void
    {
        $encoder = new HpackEncoder(0);
        $encoded = $encoder->encode([[':method', 'GET']]);
        self::assertSame("\x20\x82", $encoded);
        $decoder = new HpackDecoder();
        self::assertSame([[':method', 'GET']], $decoder->decode($encoded));
        self::assertSame(0, $decoder->getTableSize());

        $encoder128 = new HpackEncoder(128);
        $block = $encoder128->encode([[':path', '/']]);
        self::assertSame('3f61', bin2hex(substr($block, 0, 2)));
        self::assertSame("\x84", substr($block, 2));
        self::assertSame([[':path', '/']], (new HpackDecoder())->decode($block));
    }

    #[Test]
    public function defaultEncoderDoesNotEmitSizeUpdate(): void
    {
        $encoder = new HpackEncoder(4096);
        self::assertSame("\x82", $encoder->encode([[':method', 'GET']]));
    }

    #[Test]
    public function setMaxTableSizeEmitsSingleUpdateForFinalValue(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();
        self::assertSame("\x82", $encoder->encode([[':method', 'GET']]));
        $encoder->setMaxTableSize(0);
        $encoder->setMaxTableSize(128);
        $block = $encoder->encode([[':path', '/']]);
        self::assertSame('3f61', bin2hex(substr($block, 0, 2)));
        self::assertSame("\x84", substr($block, 2));
        self::assertSame([[':path', '/']], $decoder->decode($block));
        self::assertSame(128, $encoder->getMaxTableSize());
        self::assertSame(128, $decoder->getMaxTableSize());
    }

    #[Test]
    public function setMaxTableSizeToSameValueDoesNotEmitUpdate(): void
    {
        $encoder = new HpackEncoder();
        $encoder->setMaxTableSize(4096);
        self::assertSame("\x82", $encoder->encode([[':method', 'GET']]));
    }

    #[Test]
    public function setMaxTableSizeDecreaseEvictsEncoderEntries(): void
    {
        $encoder = new HpackEncoder();
        $encoder->encode([['x-one', '1'], ['x-two', '2']]);
        self::assertCount(2, $encoder->getDynamicTable());
        $encoder->setMaxTableSize(40);
        self::assertSame([['x-two', '2']], $encoder->getDynamicTable());
        self::assertSame(38, $encoder->getTableSize());
        self::assertSame(40, $encoder->getMaxTableSize());
    }

    #[Test]
    public function decoderRejectsSizeUpdateExceedingAllowedLimit(): void
    {
        $decoder = new HpackDecoder(100);
        $this->expectException(CompressionException::class);
        $decoder->decode(HpackInteger::encode(128, 5, 0x20));
    }

    #[Test]
    public function decoderRejectsSizeUpdateInTheMiddleOfHeaderBlock(): void
    {
        $decoder = new HpackDecoder();
        $this->expectException(CompressionException::class);
        $decoder->decode("\x82\x20");
    }

    #[Test]
    public function decoderAcceptsMultipleSizeUpdatesAtStart(): void
    {
        $decoder = new HpackDecoder();
        $headers = $decoder->decode("\x20\x3f\x61\x82");
        self::assertSame([[':method', 'GET']], $headers);
        self::assertSame(128, $decoder->getMaxTableSize());
    }

    #[Test]
    public function decoderAppliesSizeUpdateAndEvicts(): void
    {
        $decoder = new HpackDecoder();
        $block = (new HpackEncoder())->encode([['x-one', '1'], ['x-two', '2']]);
        self::assertSame([['x-one', '1'], ['x-two', '2']], $decoder->decode($block));
        self::assertCount(2, $decoder->getDynamicTable());

        $headers = $decoder->decode("\x20\x82");
        self::assertSame([[':method', 'GET']], $headers);
        self::assertSame([], $decoder->getDynamicTable());
        self::assertSame(0, $decoder->getTableSize());
        self::assertSame(0, $decoder->getMaxTableSize());
    }

    #[Test]
    public function decoderSetMaxTableSizeDecreaseEvictsAndIncreaseAllows(): void
    {
        $decoder = new HpackDecoder();
        $decoder->decode((new HpackEncoder())->encode([['x-one', '1'], ['x-two', '2']]));
        self::assertCount(2, $decoder->getDynamicTable());

        $decoder->setMaxTableSize(40);
        self::assertSame(40, $decoder->getMaxTableSize());
        self::assertSame([['x-two', '2']], $decoder->getDynamicTable());
        self::assertSame(38, $decoder->getTableSize());

        $decoder->setMaxTableSize(8192);
        self::assertSame(8192, $decoder->getMaxTableSize());
        self::assertSame(38, $decoder->getTableSize());
        self::assertCount(1, $decoder->getDynamicTable());

        $decoder->setMaxTableSize(0);
        self::assertSame([], $decoder->getDynamicTable());
        self::assertSame(0, $decoder->getTableSize());
    }

    #[Test]
    public function decoderRejectsZeroIndex(): void
    {
        $decoder = new HpackDecoder();
        $this->expectException(CompressionException::class);
        $decoder->decode("\x80");
    }

    #[Test]
    public function decoderRejectsOutOfRangeDynamicIndex(): void
    {
        $decoder = new HpackDecoder();
        $this->expectException(CompressionException::class);
        $decoder->decode("\xbe");
    }

    #[Test]
    public function decoderRejectsOutOfRangeNameIndex(): void
    {
        $decoder = new HpackDecoder();
        $this->expectException(CompressionException::class);
        $decoder->decode("\x7e\x00");
    }

    #[Test]
    public function decoderRejectsOutOfRangeLiteralNameIndex(): void
    {
        $decoder = new HpackDecoder();
        $this->expectException(CompressionException::class);
        $decoder->decode("\x0f\x2f\x00");
    }

    #[Test]
    public function decoderRejectsTruncatedString(): void
    {
        $decoder = new HpackDecoder();
        $this->expectException(CompressionException::class);
        $decoder->decode("\x40\x05abc");
    }

    #[Test]
    public function decoderRejectsTruncatedInteger(): void
    {
        $decoder = new HpackDecoder();
        $this->expectException(CompressionException::class);
        $decoder->decode("\x7f");
    }

    #[Test]
    public function decoderRejectsInvalidHuffmanString(): void
    {
        $decoder = new HpackDecoder();
        $this->expectException(CompressionException::class);
        $decoder->decode("\x40\x81\x00\x00");
    }

    #[Test]
    public function decoderReturnsEmptyNameAsIs(): void
    {
        $decoder = new HpackDecoder();
        self::assertSame([['', '']], $decoder->decode("\x10\x00\x00"));
    }

    #[Test]
    public function decoderStatePersistsAcrossBlocks(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();
        $first = [['x-alpha', 'one']];
        $second = [['x-beta', 'two'], ['x-alpha', 'one']];
        self::assertSame($first, $decoder->decode($encoder->encode($first)));
        $block2 = $encoder->encode($second);
        self::assertStringEndsWith("\xbf", $block2);
        self::assertSame($second, $decoder->decode($block2));
        self::assertSame($encoder->getDynamicTable(), $decoder->getDynamicTable());
    }

    #[Test]
    public function decoderResetsState(): void
    {
        $decoder = new HpackDecoder(256);
        $decoder->decode((new HpackEncoder(256))->encode([['x-alpha', 'one']]));
        self::assertCount(1, $decoder->getDynamicTable());
        $decoder->reset();
        self::assertSame([], $decoder->getDynamicTable());
        self::assertSame(0, $decoder->getTableSize());
        self::assertSame(256, $decoder->getMaxTableSize());
    }

    #[Test]
    public function decodesRfc7541AppendixC2Examples(): void
    {
        $decoder = new HpackDecoder();
        $block1 = hex2bin('400a637573746f6d2d6b65790d637573746f6d2d686561646572');
        self::assertIsString($block1);
        self::assertSame([['custom-key', 'custom-header']], $decoder->decode($block1));
        self::assertSame([['custom-key', 'custom-header']], $decoder->getDynamicTable());
        self::assertSame(55, $decoder->getTableSize());

        $decoder2 = new HpackDecoder();
        $block2 = hex2bin('040c2f73616d706c652f70617468');
        self::assertIsString($block2);
        self::assertSame([[':path', '/sample/path']], $decoder2->decode($block2));
        self::assertSame([], $decoder2->getDynamicTable());

        $decoder3 = new HpackDecoder();
        $block3 = hex2bin('100870617373776f726406736563726574');
        self::assertIsString($block3);
        self::assertSame([['password', 'secret']], $decoder3->decode($block3));
        self::assertSame([], $decoder3->getDynamicTable());
    }

    #[Test]
    public function decodesRfc7541AppendixC6ResponseExamplesWithEviction(): void
    {
        $decoder = new HpackDecoder(256);
        $block1 = hex2bin(
            '488264025885aec3771a4b6196d07abe941054d444a8200595040b8166e082a62d1bff'
            . '6e919d29ad171863c78f0b97c8e9ae82ae43d3',
        );
        self::assertIsString($block1);
        $headers1 = $decoder->decode($block1);
        self::assertSame([
            [':status', '302'],
            ['cache-control', 'private'],
            ['date', 'Mon, 21 Oct 2013 20:13:21 GMT'],
            ['location', 'https://www.example.com'],
        ], $headers1);
        self::assertSame(222, $decoder->getTableSize());
        self::assertSame([
            ['location', 'https://www.example.com'],
            ['date', 'Mon, 21 Oct 2013 20:13:21 GMT'],
            ['cache-control', 'private'],
            [':status', '302'],
        ], $decoder->getDynamicTable());

        $block2 = hex2bin('4883640effc1c0bf');
        self::assertIsString($block2);
        $headers2 = $decoder->decode($block2);
        self::assertSame([
            [':status', '307'],
            ['cache-control', 'private'],
            ['date', 'Mon, 21 Oct 2013 20:13:21 GMT'],
            ['location', 'https://www.example.com'],
        ], $headers2);
        self::assertSame(222, $decoder->getTableSize());
        self::assertSame([
            [':status', '307'],
            ['location', 'https://www.example.com'],
            ['date', 'Mon, 21 Oct 2013 20:13:21 GMT'],
            ['cache-control', 'private'],
        ], $decoder->getDynamicTable());

        $block3 = hex2bin(
            '88c16196d07abe941054d444a8200595040b8166e084a62d1bffc05a839bd9ab'
            . '77ad94e7821dd7f2e6c7b335dfdfcd5b3960d5af27087f3672c1ab270fb5291f9587'
            . '316065c003ed4ee5b1063d5007',
        );
        self::assertIsString($block3);
        $headers3 = $decoder->decode($block3);
        self::assertSame([
            [':status', '200'],
            ['cache-control', 'private'],
            ['date', 'Mon, 21 Oct 2013 20:13:22 GMT'],
            ['location', 'https://www.example.com'],
            ['content-encoding', 'gzip'],
            ['set-cookie', 'foo=ASDJKHQKBZXOQWEOPIUAXQWEOIU; max-age=3600; version=1'],
        ], $headers3);
        self::assertSame(215, $decoder->getTableSize());
        self::assertSame([
            ['set-cookie', 'foo=ASDJKHQKBZXOQWEOPIUAXQWEOIU; max-age=3600; version=1'],
            ['content-encoding', 'gzip'],
            ['date', 'Mon, 21 Oct 2013 20:13:22 GMT'],
        ], $decoder->getDynamicTable());
    }

    #[Test]
    public function encoderMatchesRfc7541AppendixC4RequestExamples(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();

        $req1 = [
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/'],
            [':authority', 'www.example.com'],
        ];
        $hex1 = '828684418cf1e3c2e5f23a6ba0ab90f4ff';
        self::assertSame($hex1, bin2hex($encoder->encode($req1)));
        $block1 = hex2bin($hex1);
        self::assertIsString($block1);
        self::assertSame($req1, $decoder->decode($block1));

        $req2 = [
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/'],
            [':authority', 'www.example.com'],
            ['cache-control', 'no-cache'],
        ];
        $hex2 = '828684be5886a8eb10649cbf';
        self::assertSame($hex2, bin2hex($encoder->encode($req2)));
        $block2 = hex2bin($hex2);
        self::assertIsString($block2);
        self::assertSame($req2, $decoder->decode($block2));

        $req3 = [
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/index.html'],
            [':authority', 'www.example.com'],
            ['custom-key', 'custom-value'],
        ];
        $hex3 = '828785bf408825a849e95ba97d7f8925a849e95bb8e8b4bf';
        self::assertSame($hex3, bin2hex($encoder->encode($req3)));
        $block3 = hex2bin($hex3);
        self::assertIsString($block3);
        self::assertSame($req3, $decoder->decode($block3));
        self::assertSame($encoder->getDynamicTable(), $decoder->getDynamicTable());
        self::assertSame($encoder->getTableSize(), $decoder->getTableSize());
    }

    #[Test]
    public function encoderAndDecoderStayConsistentForManyRandomHeaderSets(): void
    {
        mt_srand(20240501);
        $names = [
            ':method', ':path', ':scheme', ':authority', ':status',
            'accept', 'accept-encoding', 'cache-control', 'content-type', 'user-agent',
            'x-custom', 'x-request-id', 'cookie', 'authorization', 'set-cookie',
            'proxy-authorization', 'x-empty', 'x-utf8',
        ];
        $values = [
            'GET', '/', '/index.html', 'https', 'example.com', '200', 'gzip, deflate',
            'no-cache', 'application/json', 'Mozilla/5.0', 'abc123', '', 'a=b; c=d',
            'Bearer abc.def.ghi', 'значение', 'X' . str_repeat('y', 50),
        ];

        foreach ([4096, 256, 64, 0] as $tableSize) {
            $encoder = new HpackEncoder($tableSize);
            $decoder = new HpackDecoder($tableSize);
            for ($round = 0; $round < 250; $round++) {
                $count = mt_rand(0, 12);
                $headers = [];
                for ($i = 0; $i < $count; $i++) {
                    $name = $names[mt_rand(0, count($names) - 1)];
                    if (mt_rand(0, 4) === 0) {
                        $name = 'x-random-' . mt_rand(0, 30);
                    }
                    $value = $values[mt_rand(0, count($values) - 1)];
                    if (mt_rand(0, 4) === 0) {
                        $value .= '-' . mt_rand(0, 100000);
                    }
                    $headers[] = [$name, $value];
                }
                $block = $encoder->encode($headers);
                self::assertSame($headers, $decoder->decode($block));
                self::assertSame($encoder->getDynamicTable(), $decoder->getDynamicTable());
                self::assertSame($encoder->getTableSize(), $decoder->getTableSize());
                self::assertLessThanOrEqual($tableSize, $encoder->getTableSize());
            }
        }
    }

    #[Test]
    public function decoderKeepsDuplicateDynamicEntriesInOrder(): void
    {
        $decoder = new HpackDecoder(100);
        $block = "\x40\x01a\x01b\x40\x01a\x01b";
        self::assertSame([['a', 'b'], ['a', 'b']], $decoder->decode($block));
        self::assertSame([['a', 'b'], ['a', 'b']], $decoder->getDynamicTable());
        self::assertSame(68, $decoder->getTableSize());
        self::assertSame([['a', 'b']], $decoder->decode("\xbe"));

        self::assertSame([['c', 'd'], ['a', 'b']], $decoder->decode("\x40\x01c\x01d\xbf"));
        self::assertSame([['c', 'd'], ['a', 'b']], $decoder->getDynamicTable());
        self::assertSame(68, $decoder->getTableSize());
    }

    #[Test]
    public function encoderReusesDynamicNameAfterEvictingOlderEntryWithSameName(): void
    {
        $encoder = new HpackEncoder(36);
        $decoder = new HpackDecoder(36);
        $first = [['a', 'b']];
        $second = [['a', 'c']];
        self::assertSame($first, $decoder->decode($encoder->encode($first)));
        self::assertSame($second, $decoder->decode($encoder->encode($second)));
        self::assertSame([['a', 'c']], $encoder->getDynamicTable());

        $third = $encoder->encode([['a', 'd']]);
        self::assertSame(0x7E, ord($third[0]));
        self::assertSame([['a', 'd']], $decoder->decode($third));
        self::assertSame([['a', 'd']], $encoder->getDynamicTable());
    }

    #[Test]
    public function decoderEnforcesFieldCountAndHeaderListSizeLimits(): void
    {
        $block = "\x82\x84\x87\x88";

        $fieldLimited = new HpackDecoder(4096, 3, 0);
        try {
            $fieldLimited->decode($block);
            self::fail('Expected header count limit');
        } catch (CompressionException) {
            self::assertSame([], $fieldLimited->getDynamicTable());
        }

        $headerSize = 42 + 38 + 44 + 42;
        $sizeLimited = new HpackDecoder(4096, 0, $headerSize - 1);
        try {
            $sizeLimited->decode($block);
            self::fail('Expected header list size limit');
        } catch (CompressionException) {
            self::assertSame([], $sizeLimited->getDynamicTable());
        }

        $exact = new HpackDecoder(4096, 4, $headerSize);
        self::assertCount(4, $exact->decode($block));

        $override = new HpackDecoder(4096, 1, 1);
        self::assertCount(4, $override->decode($block, 10, 10_000));

        $defaultLimited = new HpackDecoder();
        try {
            $defaultLimited->decode(\str_repeat("\x82", HpackDecoder::DEFAULT_MAX_FIELD_COUNT + 1));
            self::fail('Expected default header count limit');
        } catch (CompressionException) {
            self::assertSame([], $defaultLimited->getDynamicTable());
        }
    }

    #[Test]
    public function decoderRollsBackDynamicTableAndStatsAfterCompressionError(): void
    {
        $decoder = new HpackDecoder();
        $first = $decoder->decode("\x40\x01a\x01b");
        self::assertSame([['a', 'b']], $first);
        $tableBefore = $decoder->getDynamicTable();
        $sizeBefore = $decoder->getTableSize();
        $countBefore = $decoder->getLastHeaderCount();
        $headerSizeBefore = $decoder->getLastHeaderSize();

        $brokenBlock = "\x40\x01c\x01d\x7f";
        try {
            $decoder->decode($brokenBlock);
            self::fail('Expected truncated integer error');
        } catch (CompressionException) {
            self::assertSame($tableBefore, $decoder->getDynamicTable());
            self::assertSame($sizeBefore, $decoder->getTableSize());
            self::assertSame($countBefore, $decoder->getLastHeaderCount());
            self::assertSame($headerSizeBefore, $decoder->getLastHeaderSize());
        }
    }

    #[Test]
    public function decoderRejectsIndexedAmplificationWithHeaderListLimit(): void
    {
        $decoder = new HpackDecoder(4096, 16, 200);
        $entry = "\x40\x03x-big\x7f\x01" . \str_repeat('a', 128);
        $bomb = $entry . \str_repeat("\xbe", 10);

        try {
            $decoder->decode($bomb);
            self::fail('Expected header list size limit for indexed amplification');
        } catch (CompressionException) {
            self::assertSame([], $decoder->getDynamicTable());
        }
    }

    #[Test]
    public function handlesLargeValuesAndManyHeaders(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();
        $largeValue = str_repeat('0123456789abcdef', 512);
        $largeHeaders = [
            [':method', 'POST'],
            ['content-type', 'application/octet-stream'],
            ['x-large-value', $largeValue],
            ['cookie', $largeValue],
        ];
        $start = microtime(true);
        $block = $encoder->encode($largeHeaders);
        self::assertSame($largeHeaders, $decoder->decode($block));
        self::assertSame([], $decoder->getDynamicTable());
        self::assertSame(0, $decoder->getTableSize());

        $headers = [];
        $memoryBefore = memory_get_usage();
        for ($i = 0; $i < 10000; $i++) {
            $headers[] = match ($i % 4) {
                0 => [':method', 'GET'],
                1 => [':path', '/resource/' . ($i % 100)],
                2 => ['user-agent', 'RenesansTest/1.0'],
                default => ['cookie', 'session=' . ($i % 50)],
            };
        }
        $block = $encoder->encode($headers);
        $decoded = $decoder->decode($block);
        self::assertSame($headers, $decoded);
        self::assertLessThan(5.0, microtime(true) - $start);
        self::assertLessThan(128 * 1024 * 1024, memory_get_usage() - $memoryBefore);
    }
}
