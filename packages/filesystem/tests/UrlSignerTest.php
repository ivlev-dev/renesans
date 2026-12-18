<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\UrlSigner;

final class UrlSignerTest extends TestCase
{
    private const SECRET = 'super-secret-key';

    public function testSignAndVerify(): void
    {
        $signer = new UrlSigner(self::SECRET);
        $expiresAt = 1_700_000_000;
        $signature = $signer->sign('uploads/file.txt', $expiresAt);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $signature);
        self::assertStringNotContainsString('=', $signature);
        self::assertTrue($signer->verify('uploads/file.txt', $signature, $expiresAt, 1_699_999_999));
        self::assertTrue($signer->verify('/uploads/file.txt', $signature, $expiresAt, 1_699_999_999));
    }

    public function testVerifyRejectsTamperedPathSignatureMethodAndExtra(): void
    {
        $signer = new UrlSigner(self::SECRET);
        $expiresAt = 1_700_000_000;
        $signature = $signer->sign('uploads/file.txt', $expiresAt, 'POST', ['download' => '1']);

        self::assertFalse($signer->verify('uploads/other.txt', $signature, $expiresAt, 1_699_999_999, 'POST', ['download' => '1']));
        self::assertFalse($signer->verify('uploads/file.txt', $signature . 'x', $expiresAt, 1_699_999_999, 'POST', ['download' => '1']));
        self::assertFalse($signer->verify('uploads/file.txt', $signature, $expiresAt, 1_699_999_999, 'GET', ['download' => '1']));
        self::assertFalse($signer->verify('uploads/file.txt', $signature, $expiresAt, 1_699_999_999, 'POST', ['download' => '2']));
        self::assertFalse($signer->verify('uploads/file.txt', $signature, $expiresAt + 1, $expiresAt + 1, 'POST', ['download' => '1']));
    }

    public function testVerifyRejectsExpiredAndTraversal(): void
    {
        $signer = new UrlSigner(self::SECRET);
        $expiresAt = 1_700_000_000;
        $signature = $signer->sign('a.txt', $expiresAt);

        self::assertFalse($signer->verify('a.txt', $signature, $expiresAt, $expiresAt + 1));
        self::assertFalse($signer->verify('a.txt', '', $expiresAt, $expiresAt - 1));
        self::assertFalse($signer->verify('../a.txt', $signature, $expiresAt, $expiresAt - 1));
    }

    public function testExtraDataIsCanonicalized(): void
    {
        $signer = new UrlSigner(self::SECRET);
        $expiresAt = 1_700_000_000;
        $first = $signer->sign('a.txt', $expiresAt, 'GET', ['b' => '2', 'a' => '1']);
        $second = $signer->sign('a.txt', $expiresAt, 'GET', ['a' => '1', 'b' => '2']);

        self::assertSame($first, $second);
        self::assertTrue($signer->verify('a.txt', $first, $expiresAt, $expiresAt - 1, 'GET', ['a' => '1', 'b' => '2']));
    }

    public function testKeyRotation(): void
    {
        $oldSigner = new UrlSigner('old-secret');
        $expiresAt = 1_700_000_000;
        $oldSignature = $oldSigner->sign('a.txt', $expiresAt);

        $newSigner = new UrlSigner('new-secret', 'old-secret');
        $newSignature = $newSigner->sign('a.txt', $expiresAt);

        self::assertNotSame($oldSignature, $newSignature);
        self::assertTrue($newSigner->verify('a.txt', $oldSignature, $expiresAt, $expiresAt - 1));
        self::assertTrue($newSigner->verify('a.txt', $newSignature, $expiresAt, $expiresAt - 1));
        self::assertFalse((new UrlSigner('new-secret'))->verify('a.txt', $oldSignature, $expiresAt, $expiresAt - 1));
    }

    public function testBuildUrl(): void
    {
        $signer = new UrlSigner(self::SECRET);
        $expiresAt = 1_700_000_000;
        $signed = $signer->buildUrl('https://cdn.example.com/private', 'folder/a b.txt', $expiresAt, 'GET', ['download' => 'yes']);

        self::assertStringStartsWith('https://cdn.example.com/private/folder/a%20b.txt?', $signed->url);
        self::assertSame($expiresAt, $signed->expiresAt);
        self::assertSame('GET', $signed->method);
        self::assertTrue($signer->verify('folder/a b.txt', $signed->signature, $expiresAt, $expiresAt - 1, 'GET', ['download' => 'yes']));

        $query = [];
        parse_str((string) parse_url($signed->url, PHP_URL_QUERY), $query);
        self::assertSame((string) $expiresAt, $query['expires']);
        self::assertSame($signed->signature, $query['signature']);
        self::assertSame('yes', $query['download']);

        $postSigned = $signer->buildUrl('', 'a.txt', $expiresAt, 'POST');
        self::assertStringStartsWith('/a.txt?', $postSigned->url);
        self::assertStringContainsString('method=POST', $postSigned->url);
    }

    public function testBuildUrlRejectsTraversal(): void
    {
        $signer = new UrlSigner(self::SECRET);
        $this->expectException(InvalidPathException::class);
        $signer->buildUrl('https://cdn.example.com', '../secret', 1_700_000_000);
    }

    public function testEmptySecretIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new UrlSigner('');
    }
}
