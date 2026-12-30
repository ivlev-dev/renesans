<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Http2\Http2RequestSerializer;
use Renesans\Http\Client\Internal\ProtocolException;
use Renesans\Http\Client\Internal\RequestSerializer;
use Renesans\Http\Client\Internal\ResponseDecoder;
use Renesans\Http\Message\Request;

final class PerfClientEquivalenceTest extends \PHPUnit\Framework\TestCase
{
    #[Test]
    public function requestSerializersTrustExactRequestAndValidateForeignImplementations(): void
    {
        $options = new HttpClientOptions(
            defaultHeaders: ['X-Default' => 'yes', 'X-Line' => ['a', 'b']],
        );
        $request = new Request(
            'GET',
            'http://example.com/path?x=1',
            [
                'Host' => 'ignored.example',
                'Content-Length' => '999',
                'Transfer-Encoding' => 'chunked',
                'X-Custom' => ['1', '2'],
                'User-Agent' => 'custom',
            ],
        );

        $raw = RequestSerializer::serialize($request, $options, '');
        $this->assertStringContainsString("Host: example.com\r\n", $raw);
        $this->assertStringContainsString("X-Default: yes\r\n", $raw);
        $this->assertStringContainsString("X-Line: a\r\nX-Line: b\r\n", $raw);
        $this->assertStringContainsString("X-Custom: 1\r\nX-Custom: 2\r\n", $raw);
        $this->assertStringContainsString("User-Agent: custom\r\n", $raw);
        $this->assertStringNotContainsString('999', $raw);
        $this->assertStringNotContainsString('Transfer-Encoding', $raw);
        $this->assertStringNotContainsString('Renesans HttpClient', $raw);

        $suppressed = RequestSerializer::buildHead($request, $options, null, false, suppressedHeaders: ['x-custom']);
        $this->assertStringNotContainsString('X-Custom', $suppressed->data);
        $this->assertStringContainsString("X-Default: yes\r\n", $suppressed->data);

        $h2Request = new Request(
            'GET',
            'http://example.com/path?x=1',
            [
                'Host' => 'ignored.example',
                'Content-Length' => '999',
                'X-Custom' => ['1', '2'],
                'User-Agent' => 'custom',
            ],
        );
        $h2 = Http2RequestSerializer::build($h2Request, $options, null);
        $pairs = [];

        foreach ($h2 as [$name, $value]) {
            $pairs[] = $name . ': ' . $value;
        }

        $this->assertContains('x-default: yes', $pairs);
        $this->assertContains('x-line: a', $pairs);
        $this->assertContains('x-custom: 2', $pairs);
        $this->assertContains('user-agent: custom', $pairs);
        $this->assertNotContains('host: ignored.example', $pairs);
        $this->assertNotContains('content-length: 999', $pairs);

        $withConnection = new Request('GET', 'http://example.com/', ['Connection' => 'close']);

        try {
            Http2RequestSerializer::build($withConnection, new HttpClientOptions(), null);
            $this->fail('Expected connection header rejection');
        } catch (RequestException) {
            $this->addToAssertionCount(1);
        }

        try {
            Http2RequestSerializer::build(
                new Request('GET', 'http://example.com/'),
                new HttpClientOptions(defaultHeaders: ['Connection' => 'keep-alive']),
                null,
            );
            $this->fail('Expected default connection header rejection');
        } catch (RequestException) {
            $this->addToAssertionCount(1);
        }

        $foreign = new class ('GET', 'http://example.com/') extends Request {
            public function getHeaders(): array
            {
                return ['Bad Name' => ['value']];
            }

            public function getHeaderMap(): array
            {
                return ['bad name' => ['name' => 'Bad Name', 'values' => ['value']]];
            }
        };

        try {
            RequestSerializer::buildHead($foreign, new HttpClientOptions(), null, false);
            $this->fail('Expected invalid foreign header name rejection');
        } catch (RequestException) {
            $this->addToAssertionCount(1);
        }

        try {
            Http2RequestSerializer::build($foreign, new HttpClientOptions(), null);
            $this->fail('Expected invalid foreign header name rejection in h2');
        } catch (RequestException) {
            $this->addToAssertionCount(1);
        }

        $malformed = new class ('GET', 'http://example.com/') extends Request {
            public function getHeaders(): array
            {
                return ['X-Bad' => ["bad\x00value"]];
            }
        };

        try {
            RequestSerializer::buildHead($malformed, new HttpClientOptions(), null, false);
            $this->fail('Expected invalid foreign header value rejection');
        } catch (RequestException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function responseDecoderCodingsPathMatchesDecodeAndPreservesLimits(): void
    {
        $plain = \str_repeat('large-decoded-payload-', 8000);
        $gzip = \gzencode($plain);
        $deflate = \gzcompress($plain);
        $brotli = \brotli_compress($plain);
        $zstd = \zstd_compress($plain);
        $this->assertIsString($gzip);
        $this->assertIsString($deflate);
        $this->assertIsString($brotli);
        $this->assertIsString($zstd);

        $options = new HttpClientOptions();
        $cases = [
            'gzip' => $gzip,
            'deflate' => $deflate,
            'br' => $brotli,
            'zstd' => $zstd,
        ];

        foreach ($cases as $coding => $payload) {
            $headers = ['Content-Encoding' => [$coding], 'Content-Length' => [(string) \strlen($payload)]];

            $this->assertTrue(ResponseDecoder::shouldDecode($headers, $options, 'GET', 200));
            $codings = ResponseDecoder::codingsForResponse($headers, $options, 'GET', 200);
            $this->assertIsArray($codings);
            $withCodings = ResponseDecoder::decodeWithCodings($headers, $payload, $options, $codings);
            $direct = ResponseDecoder::decode($headers, $payload, $options);
            $this->assertSame($direct, $withCodings, $coding);
            $this->assertSame($plain, $withCodings['body'], $coding);
            $this->assertSame((string) \strlen($plain), $withCodings['headers']['Content-Length'][0], $coding);
        }

        $headers = ['Content-Encoding' => ['gzip']];
        $this->assertNull(ResponseDecoder::codingsForResponse($headers, $options, 'HEAD', 200));
        $this->assertNull(ResponseDecoder::codingsForResponse($headers, $options, 'GET', 204));
        $this->assertNull(ResponseDecoder::codingsForResponse($headers, $options, 'GET', 304));
        $this->assertNull(ResponseDecoder::codingsForResponse(
            $headers,
            new HttpClientOptions(decompress: false),
            'GET',
            200,
        ));
        $this->assertNull(ResponseDecoder::codingsForResponse(
            ['Content-Encoding' => ['gzip, unknown']],
            $options,
            'GET',
            200,
        ));

        $empty = ResponseDecoder::decodeWithCodings($headers, '', $options, ['gzip']);
        $this->assertSame(['headers' => $headers, 'body' => ''], $empty);

        $gzipSmall = \gzencode('small');
        $this->assertIsString($gzipSmall);
        $broken = \substr($gzipSmall, 0, -4);

        try {
            $codings = ResponseDecoder::codingsForResponse($headers, $options, 'GET', 200);
            $this->assertIsArray($codings);
            ResponseDecoder::decodeWithCodings($headers, $broken, $options, $codings);
            $this->fail('Expected broken gzip rejection');
        } catch (ProtocolException) {
            $this->addToAssertionCount(1);
        }

        $bomb = \gzencode(\str_repeat('a', 2_000_000), 9);
        $this->assertIsString($bomb);

        try {
            $bombHeaders = ['Content-Encoding' => ['gzip'], 'Content-Length' => [(string) \strlen($bomb)]];
            $codings = ResponseDecoder::codingsForResponse(
                $bombHeaders,
                new HttpClientOptions(maxResponseBytes: 1024),
                'GET',
                200,
            );
            $this->assertIsArray($codings);
            ResponseDecoder::decodeWithCodings(
                $bombHeaders,
                $bomb,
                new HttpClientOptions(maxResponseBytes: 1024),
                $codings,
            );
            $this->fail('Expected decompression bomb rejection');
        } catch (ProtocolException $error) {
            $this->assertStringContainsString('limit', $error->getMessage());
        }

    }
}
