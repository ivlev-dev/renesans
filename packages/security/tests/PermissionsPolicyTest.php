<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Security\InvalidSecurityHeaderException;
use Renesans\Security\PermissionsPolicy;

final class PermissionsPolicyTest extends TestCase
{
    public function testBuildsFeatureAllowlists(): void
    {
        $policy = (new PermissionsPolicy())
            ->feature('camera')
            ->feature('geolocation', ['self', 'https://example.com'])
            ->feature('microphone', '()')
            ->feature('fullscreen', '*')
            ->feature('payment', 'self');

        self::assertSame(
            'camera=(), geolocation=(self "https://example.com"), microphone=(), fullscreen=*, payment=(self)',
            $policy->toString(),
        );
        self::assertSame($policy->toString(), (string) $policy);
        self::assertTrue($policy->hasFeature('camera'));
        self::assertFalse($policy->isEmpty());
        self::assertFalse($policy->hasFeature('unknown'));
    }

    public function testConvenienceMethodsAndImmutability(): void
    {
        $base = new PermissionsPolicy();
        $disabled = $base->disable('camera');
        $self = $disabled->allowSelf('microphone');
        $all = $self->allowAll('fullscreen');

        self::assertSame('', $base->toString());
        self::assertSame('camera=()', $disabled->toString());
        self::assertSame('camera=(), microphone=(self)', $self->toString());
        self::assertSame('camera=(), microphone=(self), fullscreen=*', $all->toString());
        self::assertSame('()', $disabled->getFeatures()['camera']);
    }

    public function testAcceptsQuotedAndUnquotedOriginsAndStringShorthand(): void
    {
        $policy = new PermissionsPolicy([
            'geolocation' => '(self "https://example.com" https://other.example)',
            'camera' => 'self',
            'microphone' => 'none',
            'fullscreen' => ['*'],
        ]);

        self::assertSame(
            'geolocation=(self "https://example.com" "https://other.example"), camera=(self), microphone=(), fullscreen=*',
            $policy->toString(),
        );
    }

    public function testFromStringRoundTrips(): void
    {
        $header = 'camera=(), geolocation=(self "https://example.com"), fullscreen=*';
        $policy = PermissionsPolicy::fromString($header);

        self::assertSame($header, $policy->toString());
        self::assertSame('', PermissionsPolicy::fromString('   ')->toString());
        self::assertSame(['camera' => '()', 'geolocation' => '(self "https://example.com")', 'fullscreen' => '*'], $policy->getFeatures());
    }

    public function testRejectsInvalidFeatureNamesAndOrigins(): void
    {
        $features = ['', 'cam era', "camera\r\n", '1camera', 'camera;x'];
        $origins = ['https://example.com; script-src *', "https://example.com\r\n", 'example.com', 'javascript:alert(1)', 'https://'];

        foreach ($features as $feature) {
            try {
                (new PermissionsPolicy())->feature($feature);
                self::fail('Expected exception for feature ' . $feature);
            } catch (InvalidSecurityHeaderException) {
                self::addToAssertionCount(1);
            }
        }

        foreach ($origins as $origin) {
            try {
                (new PermissionsPolicy())->feature('geolocation', [$origin]);
                self::fail('Expected exception for origin ' . $origin);
            } catch (InvalidSecurityHeaderException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRejectsMalformedHeaders(): void
    {
        $headers = [
            'camera',
            'camera=',
            'camera=(self',
            'camera=self)',
            'camera=(self "unterminated)',
            "camera=()\r\nX-Evil: 1",
            'camera=();;',
        ];

        foreach ($headers as $header) {
            try {
                PermissionsPolicy::fromString($header);
                self::fail('Expected exception for header ' . $header);
            } catch (InvalidSecurityHeaderException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
