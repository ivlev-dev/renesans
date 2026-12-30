<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests\Connection;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Connection\ConnectionError;
use Renesans\Http2\Connection\FrameValidator;
use Renesans\Http2\Connection\HeaderValidator;
use Renesans\Http2\Connection\HpackBlockScanner;
use Renesans\Http2\Connection\PriorityStore;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Ping;
use Renesans\Http2\RstStream;

final class FrameValidationTest extends TestCase
{
    #[Test]
    public function decodesControlFramesWithSharedLengthAndStreamChecks(): void
    {
        $ping = FrameValidator::decodePing(Ping::encode('12345678', true));
        self::assertSame('12345678', $ping['opaqueData']);
        self::assertTrue($ping['ack']);

        self::assertSame(
            ErrorCode::PROTOCOL_ERROR,
            $this->captureCode(static fn () => FrameValidator::decodePing(
                new Frame(FrameType::PING->value, 0, 1, '12345678'),
            )),
        );
        self::assertSame(
            ErrorCode::FRAME_SIZE_ERROR,
            $this->captureCode(static fn () => FrameValidator::decodePing(Frame::ping('1234'))),
        );

        self::assertSame(
            ErrorCode::CANCEL->value,
            FrameValidator::decodeRstStream(RstStream::encode(3, ErrorCode::CANCEL)),
        );
        self::assertSame(
            ErrorCode::PROTOCOL_ERROR,
            $this->captureCode(static fn () => FrameValidator::decodeRstStream(
                new Frame(FrameType::RST_STREAM->value, 0, 0, \pack('N', ErrorCode::CANCEL->value)),
            )),
        );
        self::assertSame(
            ErrorCode::FRAME_SIZE_ERROR,
            $this->captureCode(static fn () => FrameValidator::decodeRstStream(new Frame(FrameType::RST_STREAM->value, 0, 1, '123'))),
        );

        $goAway = FrameValidator::decodeGoAway(GoAway::encode(5, ErrorCode::NO_ERROR, 'debug'));
        self::assertSame(5, $goAway['lastStreamId']);
        self::assertSame(0, $goAway['errorCode']);
        self::assertSame('debug', $goAway['debugData']);
        self::assertSame(
            ErrorCode::FRAME_SIZE_ERROR,
            $this->captureCode(static fn () => FrameValidator::decodeGoAway(new Frame(FrameType::GOAWAY->value, 0, 0, '1234567'))),
        );
        self::assertSame(
            ErrorCode::PROTOCOL_ERROR,
            $this->captureCode(static fn () => FrameValidator::decodeGoAway(new Frame(FrameType::GOAWAY->value, 0, 1, \pack('NN', 0, 0)))),
        );
    }

    #[Test]
    public function decodesWindowUpdateDataPaddingAndPriorityPayloads(): void
    {
        self::assertSame(10, FrameValidator::decodeWindowUpdateIncrement(0, \pack('N', 10)));
        self::assertSame(10, FrameValidator::decodeWindowUpdateIncrement(1, \pack('N', 0x8000000A)));

        try {
            FrameValidator::decodeWindowUpdateIncrement(0, \pack('N', 0));
            self::fail('Expected zero increment error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
            self::assertNull($error->streamId);
        }

        try {
            FrameValidator::decodeWindowUpdateIncrement(3, \pack('N', 0));
            self::fail('Expected stream zero increment error');
        } catch (ConnectionError $error) {
            self::assertSame(3, $error->streamId);
            self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
            self::assertTrue($error->streamError);
            self::assertFalse($error->isConnectionError());
        }

        self::assertSame(
            ErrorCode::FRAME_SIZE_ERROR,
            $this->captureCode(static fn () => FrameValidator::decodeWindowUpdateIncrement(0, '123')),
        );

        self::assertSame('hello', FrameValidator::extractDataPayload(Flags::PADDED, "\x02hello\x00\x00"));
        self::assertSame('hello', FrameValidator::extractDataPayload(0, 'hello'));
        self::assertSame(
            ErrorCode::PROTOCOL_ERROR,
            $this->captureCode(static fn () => FrameValidator::extractDataPayload(Flags::PADDED, '')),
        );
        self::assertSame(
            ErrorCode::PROTOCOL_ERROR,
            $this->captureCode(static fn () => FrameValidator::extractDataPayload(Flags::PADDED, "\x05ab")),
        );

        $payload = FrameValidator::encodePriorityPayload(3, 5, 16, true);
        $priority = FrameValidator::decodePriorityPayload($payload, 3);
        self::assertSame(5, $priority['dependency']);
        self::assertSame(16, $priority['weight']);
        self::assertTrue($priority['exclusive']);
        self::assertSame(16, FrameValidator::decodePriorityPayload(\pack('NC', 5, 15), 3)['weight']);

        try {
            FrameValidator::decodePriorityPayload(\pack('NC', 3, 0), 3);
            self::fail('Expected self dependency error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
            self::assertSame(3, $error->streamId);
            self::assertTrue($error->streamError);
        }

        self::assertSame(
            ErrorCode::FRAME_SIZE_ERROR,
            $this->captureCode(static function (): void {
                FrameValidator::decodePriorityPayload('1234', 1);
            }),
        );

        self::assertNull(FrameValidator::decodeHeadersPriority(0, 'block', 1));
        $headersPriority = FrameValidator::decodeHeadersPriority(
            Flags::PADDED | Flags::PRIORITY,
            "\x00" . \pack('NC', 7, 15) . 'block',
            1,
        );
        self::assertNotNull($headersPriority);
        self::assertSame(7, $headersPriority['dependency']);
        self::assertSame(16, $headersPriority['weight']);

        try {
            FrameValidator::decodeHeadersPriority(Flags::PRIORITY, \pack('NC', 1, 0) . 'block', 1);
            self::fail('Expected headers priority self dependency error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
            self::assertSame(1, $error->streamId);
            self::assertTrue($error->streamError);
        }

        foreach ([[1, -1, 16], [1, 2, 0], [1, 2, 257], [0, 2, 16], [1, 1, 16]] as [$streamId, $dependency, $weight]) {
            try {
                FrameValidator::encodePriorityPayload($streamId, $dependency, $weight);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function mapsExceptionsToHttp2ErrorCodes(): void
    {
        self::assertSame(
            ErrorCode::FLOW_CONTROL_ERROR,
            FrameValidator::mapException(ConnectionError::stream(1, ErrorCode::FLOW_CONTROL_ERROR, 'x')),
        );
        self::assertSame(
            ErrorCode::FRAME_SIZE_ERROR,
            FrameValidator::mapException(new FrameSizeException('x')),
        );
        self::assertSame(
            ErrorCode::COMPRESSION_ERROR,
            FrameValidator::mapException(new CompressionException('x')),
        );
        self::assertSame(
            ErrorCode::PROTOCOL_ERROR,
            FrameValidator::mapException(new ProtocolException('x')),
        );
        self::assertSame(
            ErrorCode::INTERNAL_ERROR,
            FrameValidator::mapException(new \RuntimeException('x')),
        );
        self::assertSame(
            ErrorCode::CANCEL,
            FrameValidator::mapException(new \RuntimeException('x'), ErrorCode::CANCEL),
        );
    }

    #[Test]
    public function validatesHeaderPrimitivesListsAndLimits(): void
    {
        self::assertTrue(HeaderValidator::isValidName(':method'));
        self::assertTrue(HeaderValidator::isValidName('x-test_1'));
        self::assertFalse(HeaderValidator::isValidName(''));
        self::assertFalse(HeaderValidator::isValidName(':'));
        self::assertFalse(HeaderValidator::isValidName('X-Test'));
        self::assertFalse(HeaderValidator::isValidName('bad name'));

        self::assertTrue(HeaderValidator::isValidValue(''));
        self::assertTrue(HeaderValidator::isValidValue('hello world'));
        self::assertTrue(HeaderValidator::isValidValue("a\tb"));
        self::assertFalse(HeaderValidator::isValidValue(' a'));
        self::assertFalse(HeaderValidator::isValidValue('a '));
        self::assertFalse(HeaderValidator::isValidValue("a\x01b"));
        self::assertFalse(HeaderValidator::isValidValue("a\r\nb"));
        self::assertFalse(HeaderValidator::isValidValue("a\x7Fb"));
        self::assertTrue(HeaderValidator::isForbiddenConnectionHeader('connection'));
        self::assertTrue(HeaderValidator::isValidTeValue('trailers'));
        self::assertFalse(HeaderValidator::isValidTeValue('gzip'));

        $request = [
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['x-test', 'value'],
        ];
        self::assertNull(HeaderValidator::validateHeaderList($request, true, false, false, false));
        self::assertSame('Invalid header name', HeaderValidator::validateHeaderList([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['X-Test', 'value'],
        ], true, false, false));
        self::assertSame('Connection-specific header is forbidden', HeaderValidator::validateHeaderList([
            ...$request,
            ['connection', 'close'],
        ], true, false, false));
        self::assertSame('TE header may only contain trailers', HeaderValidator::validateHeaderList([
            ...$request,
            ['te', 'gzip'],
        ], true, false, false));

        $extendedConnect = [
            [':method', 'CONNECT'],
            [':protocol', 'webtransport'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/wt'],
        ];
        self::assertNull(HeaderValidator::validateHeaderList($extendedConnect, true, false, false, true));
        self::assertSame(
            'Extended CONNECT is not supported',
            HeaderValidator::validateHeaderList($extendedConnect, true, false, false, false),
        );
        self::assertSame('HTTP/2 forbids 101 Switching Protocols status', HeaderValidator::validateHeaderList([
            [':status', '101'],
        ], false, true, false));
        self::assertNull(HeaderValidator::validateHeaderList([
            [':status', '103'],
            ['link', '</style.css>; rel=preload'],
        ], false, true, false));
        self::assertSame('Pseudo-header in trailing headers', HeaderValidator::validateHeaderList([
            [':path', '/'],
            ['x-test', 'value'],
        ], false, false, true));
        self::assertNull(HeaderValidator::validateHeaderList([
            ['x-test', 'value'],
        ], false, false, true));
        self::assertSame('Missing :method pseudo-header', HeaderValidator::validateHeaderList([
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
        ], true, false, false));

        self::assertNotNull(HeaderValidator::validateHeaderList([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'bad host'],
            [':path', '/'],
        ], true, false, false));

        self::assertSame('Invalid :path pseudo-header', HeaderValidator::validateHeaderList([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', 'relative'],
        ], true, false, false));
        self::assertSame('Invalid :path pseudo-header', HeaderValidator::validateHeaderList([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/bad path'],
        ], true, false, false));
        self::assertSame('Invalid :method pseudo-header', HeaderValidator::validateHeaderList([
            [':method', 'GET POST'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
        ], true, false, false));
        self::assertSame('Invalid :protocol pseudo-header', HeaderValidator::validateHeaderList([
            [':method', 'CONNECT'],
            [':protocol', 'bad protocol'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/wt'],
        ], true, false, false, true));
        self::assertSame('Duplicate host header', HeaderValidator::validateHeaderList([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/'],
            ['host', 'a.test'],
            ['host', 'b.test'],
        ], true, false, false));
        self::assertNull(HeaderValidator::validateHeaderList([
            [':method', 'CONNECT'],
            [':authority', 'example.test:443'],
        ], true, false, false, false));

        $size = HeaderValidator::headerListSize([[':method', 'GET'], ['x-test', 'value']]);
        self::assertSame(85, $size);
        self::assertTrue(HeaderValidator::fitsHeaderListLimits($request, 5, 1024));
        self::assertFalse(HeaderValidator::fitsHeaderListLimits($request, 4, 1024));
        self::assertFalse(HeaderValidator::fitsHeaderListLimits([['x-test', str_repeat('a', 100)]], 10, 100));
    }

    #[Test]
    public function hpackBlockScannerBoundsFieldsAndRejectsTruncatedBlocks(): void
    {
        $block = (new HpackEncoder())->encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]);
        HpackBlockScanner::validate($block, 4);
        HpackBlockScanner::validate($block, 0);

        try {
            HpackBlockScanner::validate(\str_repeat("\x82", 5), 4);
            self::fail('Expected header count limit error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::ENHANCE_YOUR_CALM, $error->errorCode);
        }

        try {
            HpackBlockScanner::validate(\str_repeat("\x82", 3), 10, 100);
            self::fail('Expected header list size limit error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::ENHANCE_YOUR_CALM, $error->errorCode);
        }

        $decoder = new \Renesans\Http2\Hpack\HpackDecoder();
        $decoder->decode((new HpackEncoder())->encode([['x-large', \str_repeat('v', 120)]]));
        try {
            HpackBlockScanner::validate("\xbe\xbe", 10, 300, $decoder);
            self::fail('Expected dynamic indexed size limit error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::ENHANCE_YOUR_CALM, $error->errorCode);
        }

        foreach (["\x40", "\x00\x7F", "\x00\x05abc"] as $malformed) {
            try {
                HpackBlockScanner::validate($malformed, 10);
                self::fail('Expected compression error');
            } catch (ConnectionError $error) {
                self::assertSame(ErrorCode::COMPRESSION_ERROR, $error->errorCode);
            }
        }
    }

    #[Test]
    public function priorityStoreEvictsOldestEntriesWhenBounded(): void
    {
        $store = new PriorityStore(2);
        self::assertSame(PriorityStore::DEFAULT_MAX_ENTRIES, 256);
        $store->update(1, 0, 16);
        $store->update(2, 0, 32);
        $store->update(2, 1, 64);
        self::assertCount(2, $store->all());
        self::assertSame(['dependency' => 1, 'weight' => 64], $store->all()[2]);

        $store->update(3, 2, 128);
        self::assertSame([2, 3], \array_keys($store->all()));
        self::assertSame(['dependency' => 2, 'weight' => 128], $store->all()[3]);

        $store->remove(2);
        self::assertSame([3], \array_keys($store->all()));
        $store->clear();
        self::assertSame([], $store->all());
        self::assertSame(0, $store->count());

        try {
            new PriorityStore(0);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    private function captureCode(callable $callback): ErrorCode
    {
        try {
            $callback();
            self::fail('Expected ConnectionError');
        } catch (ConnectionError $error) {
            return $error->errorCode;
        }
    }
}
