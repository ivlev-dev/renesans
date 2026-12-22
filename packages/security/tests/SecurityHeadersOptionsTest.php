<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Security\ContentSecurityPolicy;
use Renesans\Security\CrossOriginOpenerPolicy;
use Renesans\Security\CrossOriginResourcePolicy;
use Renesans\Security\FrameOption;
use Renesans\Security\ReferrerPolicy;
use Renesans\Security\XssProtection;
use Renesans\Security\CspBuilder;
use Renesans\Security\InvalidSecurityHeaderException;
use Renesans\Security\PermissionsPolicy;
use Renesans\Security\SecurityHeadersOptions;

final class SecurityHeadersOptionsTest extends TestCase
{
    public function testDefaultsAreProductionSafe(): void
    {
        $options = new SecurityHeadersOptions();

        self::assertNull($options->csp);
        self::assertTrue($options->hsts);
        self::assertSame(31536000, $options->hstsMaxAge);
        self::assertTrue($options->hstsIncludeSubDomains);
        self::assertFalse($options->hstsPreload);
        self::assertFalse($options->hstsAlways);
        self::assertTrue($options->xContentTypeOptions);
        self::assertInstanceOf(FrameOption::class, $options->frameOptions);
        self::assertSame('DENY', $options->frameOptions->value);
        self::assertInstanceOf(ReferrerPolicy::class, $options->referrerPolicy);
        self::assertSame('strict-origin-when-cross-origin', $options->referrerPolicy->value);
        self::assertNull($options->permissionsPolicy);
        self::assertInstanceOf(CrossOriginOpenerPolicy::class, $options->crossOriginOpenerPolicy);
        self::assertSame('same-origin', $options->crossOriginOpenerPolicy->value);
        self::assertNull($options->crossOriginEmbedderPolicy);
        self::assertInstanceOf(CrossOriginResourcePolicy::class, $options->crossOriginResourcePolicy);
        self::assertSame('same-origin', $options->crossOriginResourcePolicy->value);
        self::assertInstanceOf(XssProtection::class, $options->xssProtection);
        self::assertSame('0', $options->xssProtection->value);
        self::assertTrue($options->removeServerHeader);
        self::assertTrue($options->removePoweredBy);
        self::assertSame([], $options->customHeaders);
        self::assertSame([], $options->cspNonceDirectives);
        self::assertFalse($options->overrideExisting);
    }

    public function testAcceptsCspStringAndPermissionsPolicyString(): void
    {
        $options = new SecurityHeadersOptions(
            csp: "default-src 'self'",
            permissionsPolicy: 'camera=(), geolocation=(self)',
        );

        self::assertSame("default-src 'self'", $options->csp);
        self::assertSame('camera=(), geolocation=(self)', $options->permissionsPolicy);
    }

    public function testAcceptsObjectsAndCustomHeaders(): void
    {
        $options = new SecurityHeadersOptions(
            csp: CspBuilder::strict(),
            permissionsPolicy: (new PermissionsPolicy())->feature('camera'),
            customHeaders: [
                'X-Custom' => 'value',
                'X-Multi' => ['one', 'two'],
            ],
            cspNonceDirectives: ['script-src', 'style-src'],
        );

        self::assertInstanceOf(ContentSecurityPolicy::class, $options->csp);
        self::assertInstanceOf(PermissionsPolicy::class, $options->permissionsPolicy);
        self::assertSame(['X-Custom' => 'value', 'X-Multi' => ['one', 'two']], $options->customHeaders);
    }

    public function testRejectsInvalidValues(): void
    {
        $cases = [
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(hstsMaxAge: -1),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(csp: ''),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(csp: "default-src 'self'\r\nX-Evil: 1"),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(frameOptions: 'ALLOWALL'),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(referrerPolicy: 'invalid'),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(permissionsPolicy: ''),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(permissionsPolicy: 'camera=('),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(crossOriginOpenerPolicy: 'invalid'),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(crossOriginEmbedderPolicy: 'invalid'),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(crossOriginResourcePolicy: 'invalid'),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(xssProtection: '2'),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(customHeaders: ['Bad Header' => 'x']),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(customHeaders: ['X-Test' => "a\r\nb"]),
            static fn (): SecurityHeadersOptions => new SecurityHeadersOptions(cspNonceDirectives: ['bad directive']),
        ];

        foreach ($cases as $index => $factory) {
            try {
                $factory();
                self::fail('Expected exception for case ' . $index);
            } catch (InvalidSecurityHeaderException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
