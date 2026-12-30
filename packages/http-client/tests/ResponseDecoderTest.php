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
    public function rejectsDecompressionBombWithHardOutputLimit(): void
    {
        $plain = str_repeat('a', 2_000_000);
        $payloads = [
            'gzip' => gzencode($plain, 9),
            'deflate' => gzcompress($plain, 9),
        ];

        if (function_exists('brotli_compress')) {
            $payloads['br'] = brotli_compress($plain);
        }

        if (function_exists('zstd_compress')) {
            $payloads['zstd'] = zstd_compress($plain);
        }

        $options = new HttpClientOptions(maxResponseBytes: 1024);

        foreach ($payloads as $coding => $payload) {
            self::assertIsString($payload);

            try {
                ResponseDecoder::decode(
                    ['Content-Encoding' => [$coding], 'Content-Length' => [(string) strlen($payload)]],
                    $payload,
                    $options,
                );
                self::fail('Expected size limit exception for ' . $coding);
            } catch (ProtocolException $error) {
                self::assertStringContainsString('limit', $error->getMessage());
            }
        }
    }

    #[Test]
    public function rejectsCompositeStageAboveLimit(): void
    {
        $plain = str_repeat('b', 20_000);
        $gzip = gzencode($plain, 9);
        self::assertIsString($gzip);

        if (!function_exists('brotli_compress')) {
            $this->addToAssertionCount(1);

            return;
        }

        $combo = brotli_compress($gzip);
        self::assertIsString($combo);

        $this->expectException(ProtocolException::class);
        ResponseDecoder::decode(
            ['Content-Encoding' => ['gzip, br'], 'Content-Length' => [(string) strlen($combo)]],
            $combo,
            new HttpClientOptions(maxResponseBytes: 10_000),
        );
    }

    #[Test]
    public function removesHopByHopHeadersAfterDecoding(): void
    {
        $gzip = gzencode('hop-by-hop body');
        self::assertIsString($gzip);

        $decoded = ResponseDecoder::decode(
            [
                'Content-Encoding' => ['gzip'],
                'Content-Length' => [(string) strlen($gzip)],
                'Transfer-Encoding' => ['chunked'],
                'Connection' => ['keep-alive, X-Remove'],
                'Keep-Alive' => ['timeout=5'],
                'Proxy-Connection' => ['keep-alive'],
                'X-Remove' => ['secret'],
                'X-Keep' => ['yes'],
            ],
            $gzip,
            new HttpClientOptions(),
        );

        self::assertSame('hop-by-hop body', $decoded['body']);
        self::assertArrayNotHasKey('Content-Encoding', $decoded['headers']);
        self::assertArrayNotHasKey('Transfer-Encoding', $decoded['headers']);
        self::assertArrayNotHasKey('Connection', $decoded['headers']);
        self::assertArrayNotHasKey('Keep-Alive', $decoded['headers']);
        self::assertArrayNotHasKey('Proxy-Connection', $decoded['headers']);
        self::assertArrayNotHasKey('X-Remove', $decoded['headers']);
        self::assertSame(['yes'], $decoded['headers']['X-Keep']);
        self::assertSame(['15'], $decoded['headers']['Content-Length']);
    }

    #[Test]
    public function preservesSemanticHeadersForEmptyEncodedBodies(): void
    {
        $codings = ['gzip', 'zstd', 'br'];
        $headers = [
            'Content-Encoding' => ['gzip, br'],
            'Content-Length' => ['123'],
        ];

        foreach ($codings as $coding) {
            $sourceHeaders = [
                'Content-Encoding' => [$coding],
                'Content-Length' => ['123'],
            ];
            $decoded = ResponseDecoder::decode($sourceHeaders, '', new HttpClientOptions());
            self::assertSame('', $decoded['body']);
            self::assertSame($sourceHeaders, $decoded['headers']);

            $emptyLengthHeaders = [
                'content-encoding' => [$coding],
                'content-length' => ['0'],
                'connection' => ['keep-alive'],
                'transfer-encoding' => ['chunked'],
            ];
            $emptyLengthDecoded = ResponseDecoder::decode(
                $emptyLengthHeaders,
                '',
                new HttpClientOptions(),
            );
            self::assertSame('', $emptyLengthDecoded['body']);
            self::assertSame($emptyLengthHeaders, $emptyLengthDecoded['headers']);
        }

        $untouched = ResponseDecoder::decode($headers, '', new HttpClientOptions());
        self::assertSame($headers, $untouched['headers']);
    }

    #[Test]
    public function shouldNotDecodeNoBodyMethodsStatusesAndInformationalResponses(): void
    {
        $options = new HttpClientOptions();
        $headers = ['Content-Encoding' => ['gzip'], 'Content-Length' => ['123']];

        self::assertFalse(ResponseDecoder::shouldDecode($headers, $options, 'HEAD', 200));
        self::assertFalse(ResponseDecoder::shouldDecode($headers, $options, 'GET', 204));
        self::assertFalse(ResponseDecoder::shouldDecode($headers, $options, 'GET', 304));
        self::assertFalse(ResponseDecoder::shouldDecode($headers, $options, 'GET', 100));
        self::assertFalse(ResponseDecoder::shouldDecode($headers, $options, 'GET', 103));
        self::assertTrue(ResponseDecoder::shouldDecode($headers, $options, 'GET', 200));
        self::assertTrue(ResponseDecoder::shouldDecode($headers, $options, 'POST', 201));
    }

    #[Test]
    public function rejectsCorruptedGzipCrcAndTruncatedStreams(): void
    {
        $gzip = gzencode('checksum data');
        self::assertIsString($gzip);
        $corruptedCrc = substr($gzip, 0, -8) . strrev(substr($gzip, -8));
        $truncated = substr($gzip, 0, -4);

        foreach ([$corruptedCrc, $truncated] as $payload) {
            try {
                ResponseDecoder::decode(
                    ['Content-Encoding' => ['gzip'], 'Content-Length' => [(string) strlen($payload)]],
                    $payload,
                    new HttpClientOptions(),
                );
                self::fail('Expected corrupt gzip rejection');
            } catch (ProtocolException) {
                $this->addToAssertionCount(1);
            }
        }

        if (function_exists('zstd_compress')) {
            $zstd = zstd_compress('checksum data');
            self::assertIsString($zstd);

            try {
                ResponseDecoder::decode(
                    ['Content-Encoding' => ['zstd'], 'Content-Length' => [(string) strlen($zstd)]],
                    substr($zstd, 0, -3),
                    new HttpClientOptions(),
                );
                self::fail('Expected truncated zstd rejection');
            } catch (ProtocolException) {
                $this->addToAssertionCount(1);
            }
        }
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
