<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Security\ContentSecurityPolicy;
use Renesans\Security\CspBuilder;
use Renesans\Security\CspNonce;
use Renesans\Security\InvalidSecurityHeaderException;

final class ContentSecurityPolicyTest extends TestCase
{
    public function testBuildsDirectivesWithAutoQuotedKeywordsAndLists(): void
    {
        $policy = (new ContentSecurityPolicy())
            ->directive('default-src', ['self', 'https://cdn.example.com'])
            ->directive('script-src', "self 'strict-dynamic'")
            ->directive('upgrade-insecure-requests');

        self::assertSame(
            "default-src 'self' https://cdn.example.com; script-src 'self' 'strict-dynamic'; upgrade-insecure-requests",
            $policy->toString(),
        );
        self::assertSame($policy->toString(), (string) $policy);
        self::assertSame('Content-Security-Policy', $policy->headerName());
        self::assertFalse($policy->isReportOnly());
        self::assertSame(["'self'", 'https://cdn.example.com'], $policy->getDirective('default-src'));
        self::assertSame([], $policy->getDirective('upgrade-insecure-requests'));
        self::assertNull($policy->getDirective('unknown'));
        self::assertTrue($policy->hasDirective('default-src'));
    }

    public function testFluentMethodsReturnNewInstances(): void
    {
        $base = new ContentSecurityPolicy();
        $withDefault = $base->directive('default-src', "'self'");
        $withScript = $withDefault->directive('script-src', "'self'");
        $withValue = $withScript->addDirectiveValue('script-src', 'https://cdn.example.com');
        $removed = $withValue->removeDirective('script-src');

        self::assertSame('', $base->toString());
        self::assertSame("default-src 'self'", $withDefault->toString());
        self::assertSame("default-src 'self'; script-src 'self' https://cdn.example.com", $withValue->toString());
        self::assertSame("default-src 'self'", $removed->toString());
    }

    public function testConstructorAcceptsDirectiveMapAndReportOnly(): void
    {
        $policy = new ContentSecurityPolicy(
            ['default-src' => "'self'", 'upgrade-insecure-requests' => true, 'img-src' => ['data:', 'https:']],
            true,
        );

        self::assertTrue($policy->isReportOnly());
        self::assertSame('Content-Security-Policy-Report-Only', $policy->headerName());
        self::assertSame(
            "default-src 'self'; upgrade-insecure-requests; img-src data: https:",
            $policy->toString(),
        );
        self::assertSame('Content-Security-Policy', $policy->reportOnly(false)->headerName());
    }

    public function testReportUriReportToAndSandbox(): void
    {
        $policy = new ContentSecurityPolicy([
            'sandbox' => ['allow-scripts', 'allow-forms'],
            'report-uri' => '/csp-report',
            'report-to' => 'csp-endpoint',
        ]);

        self::assertSame(
            'sandbox allow-scripts allow-forms; report-uri /csp-report; report-to csp-endpoint',
            $policy->toString(),
        );
    }

    public function testNonceGenerationIsReusedAndValidBase64(): void
    {
        $policy = new ContentSecurityPolicy();
        $nonce = $policy->addNonce('script-src');

        self::assertSame($nonce, $policy->getNonce());
        self::assertSame(1, preg_match('/^[A-Za-z0-9+\/]+=*$/', $nonce));
        self::assertSame(24, strlen($nonce));

        self::assertSame($nonce, $policy->addNonce('style-src'));
        self::assertSame(
            "script-src 'nonce-" . $nonce . "'; style-src 'nonce-" . $nonce . "'",
            $policy->toString(),
        );
        self::assertStringNotContainsString('nonce-' . $nonce . "' 'nonce-", $policy->toString());
    }

    public function testWithNonceIsImmutableAndValidatesInput(): void
    {
        $base = (new ContentSecurityPolicy())->directive('script-src', "'self'");
        $nonce = CspNonce::generate()->value;
        $withNonce = $base->withNonce($nonce, ['script-src', 'style-src']);

        self::assertNull($base->getNonce());
        self::assertStringNotContainsString('nonce-', $base->toString());
        self::assertSame($nonce, $withNonce->getNonce());
        self::assertSame(
            "script-src 'self' 'nonce-" . $nonce . "'; style-src 'nonce-" . $nonce . "'",
            $withNonce->toString(),
        );
        self::assertSame("'nonce-" . $nonce . "'", ContentSecurityPolicy::nonceValue($nonce));
    }

    public function testHashes(): void
    {
        $hash = base64_encode(hash('sha256', 'body', true));
        $policy = (new ContentSecurityPolicy())
            ->directive('script-src', ContentSecurityPolicy::hashValue('sha256', $hash))
            ->addHash('style-src', 'sha512', $hash);

        self::assertSame("script-src 'sha256-" . $hash . "'; style-src 'sha512-" . $hash . "'", $policy->toString());
    }

    public function testFromStringParsesAndRoundTrips(): void
    {
        $header = "default-src 'self'; script-src 'self' 'nonce-abc123' https://cdn.example.com; upgrade-insecure-requests";
        $policy = ContentSecurityPolicy::fromString($header);

        self::assertSame($header, $policy->toString());
        self::assertSame($header, ContentSecurityPolicy::fromString($header, true)->toString());
        self::assertTrue(ContentSecurityPolicy::fromString($header, true)->isReportOnly());
    }

    public function testCspBuilderStrictAndDefault(): void
    {
        $strict = CspBuilder::strict();
        $default = CspBuilder::default();

        self::assertSame("'none'", $strict->getDirective('frame-ancestors')[0] ?? null);
        self::assertContains("'self'", $strict->getDirective('script-src') ?? []);
        self::assertNotContains("'unsafe-inline'", $strict->getDirective('style-src') ?? []);
        self::assertTrue($strict->hasDirective('upgrade-insecure-requests'));
        self::assertSame("'none'", $strict->getDirective('object-src')[0] ?? null);

        self::assertSame("'self'", $default->getDirective('frame-ancestors')[0] ?? null);
        self::assertContains("'unsafe-inline'", $default->getDirective('style-src') ?? []);
        self::assertContains('data:', $default->getDirective('img-src') ?? []);
    }

    public function testRejectsInvalidDirectiveNames(): void
    {
        foreach (['', 'default_src', 'script src', "script\r\nsrc", '1script', 'script;src'] as $name) {
            try {
                (new ContentSecurityPolicy())->directive($name, "'self'");
                self::fail('Expected exception for directive ' . $name);
            } catch (InvalidSecurityHeaderException) {
                self::assertTrue(true);
            }
        }
    }

    public function testRejectsInjectionInValues(): void
    {
        $badValues = [
            "'self'; script-src *",
            "https://example.com\r\nX-Injected: 1",
            "https://example.com\n",
            "javascript:alert(1);",
            "'self' ; default-src *",
            'https://example.com"',
            "'unterminated",
            "https://example.com`",
            "https://example.com\\",
        ];

        foreach ($badValues as $value) {
            try {
                (new ContentSecurityPolicy())->directive('script-src', [$value]);
                self::fail('Expected exception for value ' . $value);
            } catch (InvalidSecurityHeaderException) {
                self::assertTrue(true);
            }
        }
    }

    public function testRejectsInvalidInputsFromStringAndHelpers(): void
    {
        $headers = [
            "default-src 'self'\r\nX-Evil: 1",
            "default-src 'self'\0",
            "default-src 'self'; bad_name 'self'",
            "default-src 'unterminated",
        ];

        foreach ($headers as $header) {
            try {
                ContentSecurityPolicy::fromString($header);
                self::fail('Expected exception for header ' . $header);
            } catch (InvalidSecurityHeaderException) {
                self::assertTrue(true);
            }
        }

        $this->expectException(InvalidSecurityHeaderException::class);
        ContentSecurityPolicy::hashValue('md5', 'abc');
    }

    public function testWithNonceRejectsInvalidNonce(): void
    {
        $this->expectException(InvalidSecurityHeaderException::class);
        (new ContentSecurityPolicy())->withNonce("bad nonce\n", 'default-src');
    }

    public function testAddDirectiveValueRejectsWhitespace(): void
    {
        $this->expectException(InvalidSecurityHeaderException::class);
        (new ContentSecurityPolicy())->addDirectiveValue('default-src', "'self' 'unsafe-inline'");
    }

    public function testFromStringCacheReturnsIndependentInstances(): void
    {
        $header = "default-src 'self'; script-src 'self'";
        $first = ContentSecurityPolicy::fromString($header);
        $nonce = $first->addNonce('script-src');

        self::assertNotNull($nonce);
        self::assertStringContainsString('nonce-', $first->toString());

        $second = ContentSecurityPolicy::fromString($header);
        self::assertNull($second->getNonce());
        self::assertSame($header, $second->toString());

        $reportOnly = ContentSecurityPolicy::fromString($header, true);
        self::assertTrue($reportOnly->isReportOnly());
        self::assertFalse(ContentSecurityPolicy::fromString($header)->isReportOnly());
        self::assertSame($header, $reportOnly->toString());
        self::assertNotSame($second, ContentSecurityPolicy::fromString($header));
    }

    public function testFromStringCacheIsBoundedByEntriesAndBytes(): void
    {
        $cacheSize = \Closure::bind(
            static fn (): int => count(self::$parsedCache),
            null,
            ContentSecurityPolicy::class,
        );
        self::assertIsCallable($cacheSize);

        $longHeader = "default-src 'self'; img-src " . str_repeat('a', 9000);
        $beforeLong = $cacheSize();
        ContentSecurityPolicy::fromString($longHeader);
        self::assertSame($beforeLong, $cacheSize());

        for ($i = 0; $i < 4400; $i++) {
            $policy = ContentSecurityPolicy::fromString(
                "default-src 'self'; img-src https://cdn{$i}.example.com; script-src 'self' 'nonce-abc{$i}'",
            );
            self::assertSame(["'self'"], $policy->getDirective('default-src'));
        }

        $stats = \Closure::bind(
            static fn (): array => [count(self::$parsedCache), self::$parsedCacheBytes],
            null,
            ContentSecurityPolicy::class,
        );
        self::assertIsCallable($stats);
        $result = $stats();
        self::assertIsArray($result);
        self::assertLessThanOrEqual(4096, $result[0]);
        self::assertLessThanOrEqual(524288, $result[1]);
        self::assertGreaterThan(0, $result[0]);
    }
}
