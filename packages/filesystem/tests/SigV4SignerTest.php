<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\Filesystem\S3\SigV4Signer;

final class SigV4SignerTest extends TestCase
{
    public function testOfficialGetVanillaVector(): void
    {
        $signer = new SigV4Signer(
            'AKIDEXAMPLE',
            'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
            'us-east-1',
            null,
            'service',
        );

        $timestamp = gmmktime(12, 36, 0, 8, 30, 2015);
        self::assertIsInt($timestamp);
        $headers = $signer->signRequest(
            'GET',
            '/',
            [],
            ['host' => 'example.amazonaws.com'],
            hash('sha256', ''),
            $timestamp,
        );

        self::assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/service/aws4_request, '
            . 'SignedHeaders=host;x-amz-date, Signature=5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31',
            $headers['Authorization'],
        );
        self::assertSame('20150830T123600Z', $headers['x-amz-date']);
    }

    public function testCanonicalizationHelpers(): void
    {
        self::assertSame('a%20b%2Fc~-_.', SigV4Signer::uriEncode('a b/c~-_.'));
        self::assertSame('a%20b/c~-_.', SigV4Signer::uriEncode('a b/c~-_.', false));
        self::assertSame('/bucket/folder/a%20b/%D1%84.txt', SigV4Signer::canonicalUri('/bucket/folder/a b/ф.txt'));
        self::assertSame('/', SigV4Signer::canonicalUri(''));
        self::assertSame('a=1&b%20c=x%20y&c=2', SigV4Signer::canonicalQuery(['b c' => 'x y', 'c' => '2', 'a' => '1']));
        self::assertSame('', SigV4Signer::canonicalQuery([]));
    }

    public function testSignRequestAddsS3HeadersAndSessionToken(): void
    {
        $signer = new SigV4Signer('AKID', 'SECRET', 'eu-central-1', 'TOKEN');
        $headers = $signer->signRequest(
            'PUT',
            '/bucket/a.txt',
            ['x-id' => 'PutObject'],
            ['host' => 's3.example.com', 'content-type' => 'text/plain'],
            hash('sha256', 'hello'),
            1_700_000_000,
        );

        self::assertSame('TOKEN', $headers['x-amz-security-token']);
        self::assertSame(hash('sha256', 'hello'), $headers['x-amz-content-sha256']);
        self::assertSame('20231114T221320Z', $headers['x-amz-date']);
        self::assertStringStartsWith(
            'AWS4-HMAC-SHA256 Credential=AKID/20231114/eu-central-1/s3/aws4_request, SignedHeaders=content-type;host;x-amz-content-sha256;x-amz-date;x-amz-security-token, Signature=',
            $headers['Authorization'],
        );
    }

    public function testSignRequestRequiresHost(): void
    {
        $signer = new SigV4Signer('AKID', 'SECRET', 'us-east-1');
        $this->expectException(InvalidArgumentException::class);
        $signer->signRequest('GET', '/', [], [], hash('sha256', ''), 1_700_000_000);
    }

    public function testPresignProducesSignedQuery(): void
    {
        $signer = new SigV4Signer('AKID', 'SECRET', 'us-east-1');
        $timestamp = gmmktime(12, 36, 0, 8, 30, 2015);
        self::assertIsInt($timestamp);
        $query = $signer->presign(
            'GET',
            '/bucket/folder/a b.txt',
            ['versionId' => '1'],
            ['host' => 's3.example.com'],
            $timestamp,
            3600,
        );

        parse_str($query, $params);
        self::assertSame('AWS4-HMAC-SHA256', $params['X-Amz-Algorithm']);
        self::assertSame('AKID/20150830/us-east-1/s3/aws4_request', $params['X-Amz-Credential']);
        self::assertSame('20150830T123600Z', $params['X-Amz-Date']);
        self::assertSame('3600', $params['X-Amz-Expires']);
        self::assertSame('host', $params['X-Amz-SignedHeaders']);
        self::assertSame('1', $params['versionId']);
        self::assertIsString($params['X-Amz-Signature']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $params['X-Amz-Signature']);
        self::assertStringStartsWith(
            'X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKID%2F20150830%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20150830T123600Z&X-Amz-Expires=3600&X-Amz-Signature=',
            $query,
        );
        self::assertStringContainsString('&X-Amz-SignedHeaders=host&versionId=1', $query);
    }

    public function testPresignIncludesSessionToken(): void
    {
        $signer = new SigV4Signer('AKID', 'SECRET', 'us-east-1', 'TOKEN');
        $query = $signer->presign('GET', '/a', [], ['host' => 's3.example.com'], 1_700_000_000, 60);

        self::assertStringContainsString('X-Amz-Security-Token=TOKEN', $query);
    }

    public function testPresignRejectsInvalidExpiry(): void
    {
        $signer = new SigV4Signer('AKID', 'SECRET', 'us-east-1');

        try {
            $signer->presign('GET', '/a', [], ['host' => 's3.example.com'], 1_700_000_000, 0);
            self::fail('Expected exception for zero expiry');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $signer->presign('GET', '/a', [], ['host' => 's3.example.com'], 1_700_000_000, 604801);
    }

    public function testSigningKeyIsDeterministic(): void
    {
        $first = SigV4Signer::signingKey('secret', '20231114', 'us-east-1', 's3');
        $second = SigV4Signer::signingKey('secret', '20231114', 'us-east-1', 's3');

        self::assertSame($first, $second);
        self::assertSame(32, strlen($first));
    }

    public function testPresignOverridesUserSuppliedSignatureParameter(): void
    {
        $signer = new SigV4Signer('AKID', 'SECRET', 'us-east-1');
        $query = $signer->presign(
            'GET',
            '/bucket/a.txt',
            ['X-Amz-Signature' => 'deadbeef'],
            ['host' => 's3.example.com'],
            1_700_000_000,
            60,
        );

        self::assertSame(1, substr_count($query, 'X-Amz-Signature='));
        parse_str($query, $params);
        self::assertIsString($params['X-Amz-Signature']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $params['X-Amz-Signature']);
        self::assertNotSame('deadbeef', $params['X-Amz-Signature']);
    }

    public function testCanonicalUriCacheMatchesDirectEncodingForUnicodeAndSpaces(): void
    {
        $path = '/bucket/folder/a b/файл.txt?x=1';
        $expected = str_replace('%2F', '/', rawurlencode($path));
        $encoded = SigV4Signer::canonicalUri($path);
        self::assertSame($expected, $encoded);
        self::assertSame($encoded, SigV4Signer::canonicalUri($path));
        self::assertSame('/plain/path.txt', SigV4Signer::canonicalUri('/plain/path.txt'));
    }
}
