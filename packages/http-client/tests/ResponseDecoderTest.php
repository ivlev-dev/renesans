<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\ProtocolException;
use Renesans\Http\Client\Internal\ResponseDecoder;

final class ResponseDecoderTest extends TestCase
{
    #[Test]
    public function decodesGzipAndXGzip(): void
    {
        $plain = 'hello gzip world';
        $gzip = gzencode($plain);
        self::assertNotFalse($gzip);

        foreach (['gzip', 'x-gzip', 'GZIP'] as $encoding) {
            $decoded = ResponseDecoder::decode(
                ['Content-Encoding' => [$encoding], 'Content-Length' => [(string) strlen($gzip)]],
                $gzip,
                new HttpClientOptions(),
            );

            self::assertSame($plain, $decoded['body']);
            self::assertArrayNotHasKey('Content-Encoding', $decoded['headers']);
            self::assertSame((string) strlen($plain), $decoded['headers']['Content-Length'][0]);
        }
    }

    #[Test]
    public function decodesZlibAndRawDeflate(): void
    {
        $plain = 'hello deflate world';
        $options = new HttpClientOptions();

        $compressed = gzcompress($plain);
        self::assertNotFalse($compressed);
        $deflated = gzdeflate($plain);
        self::assertNotFalse($deflated);

        foreach ([$compressed, $deflated] as $deflate) {
            $decoded = ResponseDecoder::decode(
                ['content-encoding' => ['deflate'], 'content-length' => [(string) strlen($deflate)]],
                $deflate,
                $options,
            );

            self::assertSame($plain, $decoded['body']);
            self::assertArrayNotHasKey('content-encoding', $decoded['headers']);
            self::assertSame((string) strlen($plain), $decoded['headers']['content-length'][0]);
        }
    }

    #[Test]
    public function decodesBrotliAndZstd(): void
    {
        $plain = 'hello modern compression';
        $options = new HttpClientOptions();
        $brotli = brotli_compress($plain);
        $zstd = zstd_compress($plain);
        self::assertIsString($brotli);
        self::assertIsString($zstd);

        $decodedBrotli = ResponseDecoder::decode(
            ['Content-Encoding' => ['br'], 'Content-Length' => [(string) strlen($brotli)]],
            $brotli,
            $options,
        );
        self::assertSame($plain, $decodedBrotli['body']);
        self::assertArrayNotHasKey('Content-Encoding', $decodedBrotli['headers']);
        self::assertSame((string) strlen($plain), $decodedBrotli['headers']['Content-Length'][0]);

        $decodedZstd = ResponseDecoder::decode(
            ['Content-Encoding' => ['zstd'], 'Content-Length' => [(string) strlen($zstd)]],
            $zstd,
            $options,
        );
        self::assertSame($plain, $decodedZstd['body']);
        self::assertArrayNotHasKey('Content-Encoding', $decodedZstd['headers']);
        self::assertSame((string) strlen($plain), $decodedZstd['headers']['Content-Length'][0]);
    }

    #[Test]
    public function decodesMultipleCodingsInReverseOrder(): void
    {
        $plain = 'combo compression';
        $options = new HttpClientOptions();
        $gzip = gzencode($plain);
        self::assertNotFalse($gzip);
        $brotliAfterGzip = brotli_compress($gzip);
        self::assertIsString($brotliAfterGzip);
        $zstdAfterBrotli = zstd_compress($brotliAfterGzip);
        self::assertIsString($zstdAfterBrotli);

        $decoded = ResponseDecoder::decode(
            [
                'Content-Encoding' => ['gzip, br, zstd'],
                'Content-Length' => [(string) strlen($zstdAfterBrotli)],
            ],
            $zstdAfterBrotli,
            $options,
        );
        self::assertSame($plain, $decoded['body']);
        self::assertArrayNotHasKey('Content-Encoding', $decoded['headers']);
        self::assertSame((string) strlen($plain), $decoded['headers']['Content-Length'][0]);

        $multipleHeaders = ResponseDecoder::decode(
            [
                'Content-Encoding' => ['gzip', 'br'],
                'Content-Length' => [(string) strlen($brotliAfterGzip)],
            ],
            $brotliAfterGzip,
            $options,
        );
        self::assertSame($plain, $multipleHeaders['body']);
        self::assertArrayNotHasKey('Content-Encoding', $multipleHeaders['headers']);

        $withIdentity = ResponseDecoder::decode(
            [
                'Content-Encoding' => ['identity, gzip'],
                'Content-Length' => [(string) strlen($gzip)],
            ],
            $gzip,
            $options,
        );
        self::assertSame($plain, $withIdentity['body']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenCodings(): iterable
    {
        yield 'gzip' => ['gzip'];
        yield 'deflate' => ['deflate'];
        yield 'br' => ['br'];
        yield 'zstd' => ['zstd'];
        yield 'combo' => ['gzip, br'];
    }

    #[Test]
    #[DataProvider('brokenCodings')]
    public function rejectsBrokenCompressedBody(string $encoding): void
    {
        $this->expectException(ProtocolException::class);
        ResponseDecoder::decode(
            ['Content-Encoding' => [$encoding], 'Content-Length' => ['4']],
            'nope',
            new HttpClientOptions(),
        );
    }

    #[Test]
    public function leavesUnknownCodingEmptyBodyAndDisabledDecompressionUntouched(): void
    {
        $options = new HttpClientOptions();
        $headers = ['Content-Encoding' => ['compress'], 'Content-Length' => ['4']];
        $unknown = ResponseDecoder::decode($headers, 'data', $options);
        self::assertSame($headers, $unknown['headers']);
        self::assertSame('data', $unknown['body']);

        $mixed = ResponseDecoder::decode(
            ['Content-Encoding' => ['gzip, unknown'], 'Content-Length' => ['4']],
            'data',
            $options,
        );
        self::assertSame('data', $mixed['body']);
        self::assertSame(['Content-Encoding' => ['gzip, unknown'], 'Content-Length' => ['4']], $mixed['headers']);

        $empty = ResponseDecoder::decode(
            ['Content-Encoding' => ['br'], 'Content-Length' => ['0']],
            '',
            $options,
        );
        self::assertSame('', $empty['body']);
        self::assertSame(['Content-Encoding' => ['br'], 'Content-Length' => ['0']], $empty['headers']);

        $gzip = gzencode('raw');
        self::assertIsString($gzip);
        $disabledHeaders = ['Content-Encoding' => ['gzip'], 'Content-Length' => [(string) strlen($gzip)]];
        $disabled = ResponseDecoder::decode($disabledHeaders, $gzip, new HttpClientOptions(decompress: false));
        self::assertSame($disabledHeaders, $disabled['headers']);
        self::assertSame($gzip, $disabled['body']);
    }

    #[Test]
    public function rejectsDecodedBodyAboveMaxResponseBytes(): void
    {
        $gzip = gzencode(str_repeat('a', 100));
        self::assertIsString($gzip);

        $this->expectException(ProtocolException::class);
        ResponseDecoder::decode(
            ['Content-Encoding' => ['gzip']],
            $gzip,
            new HttpClientOptions(maxResponseBytes: 10),
        );
    }

    #[Test]
    public function shouldDecodeDetectsSupportedCompositeAndDisabledCases(): void
    {
        $options = new HttpClientOptions();
        self::assertTrue(ResponseDecoder::shouldDecode(['Content-Encoding' => ['gzip']], $options));
        self::assertTrue(ResponseDecoder::shouldDecode(['Content-Encoding' => ['x-gzip']], $options));
        self::assertTrue(ResponseDecoder::shouldDecode(['Content-Encoding' => ['deflate']], $options));
        self::assertTrue(ResponseDecoder::shouldDecode(['Content-Encoding' => ['br']], $options));
        self::assertTrue(ResponseDecoder::shouldDecode(['Content-Encoding' => ['zstd']], $options));
        self::assertTrue(ResponseDecoder::shouldDecode(['Content-Encoding' => ['gzip, br']], $options));
        self::assertTrue(ResponseDecoder::shouldDecode(['Content-Encoding' => ['identity, zstd']], $options));
        self::assertFalse(ResponseDecoder::shouldDecode(['Content-Encoding' => ['identity']], $options));
        self::assertFalse(ResponseDecoder::shouldDecode(['Content-Encoding' => ['unknown']], $options));
        self::assertFalse(ResponseDecoder::shouldDecode(['Content-Encoding' => ['gzip, unknown']], $options));
        self::assertFalse(ResponseDecoder::shouldDecode(['Content-Encoding' => ['']], $options));
        self::assertFalse(ResponseDecoder::shouldDecode([], $options));
        self::assertFalse(ResponseDecoder::shouldDecode(
            ['Content-Encoding' => ['gzip']],
            new HttpClientOptions(decompress: false),
        ));
    }
}
