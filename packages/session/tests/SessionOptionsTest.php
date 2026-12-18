<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Cookie\CookieSigner;
use Renesans\Cookie\SameSite;
use Renesans\Session\SessionOptions;

final class SessionOptionsTest extends TestCase
{
    #[Test]
    public function itHasProductionDefaults(): void
    {
        $options = new SessionOptions();

        self::assertSame('renesans_session', $options->cookieName);
        self::assertSame(0, $options->cookieLifetime);
        self::assertSame(1800, $options->idleTimeout);
        self::assertSame(86400, $options->absoluteTimeout);
        self::assertTrue($options->secure);
        self::assertTrue($options->httpOnly);
        self::assertSame(SameSite::Lax, $options->sameSite);
        self::assertSame('/', $options->path);
        self::assertNull($options->domain);
        self::assertFalse($options->partitioned);
        self::assertNull($options->signer);
        self::assertSame(2, $options->gcProbability);
        self::assertSame(32, $options->idBytes);
        self::assertEquals($options, SessionOptions::default());
    }

    #[Test]
    public function itAcceptsCustomValues(): void
    {
        $signer = new CookieSigner('secret');
        $options = new SessionOptions(
            cookieName: '__Host-session',
            cookieLifetime: 3600,
            idleTimeout: 600,
            absoluteTimeout: 7200,
            secure: true,
            httpOnly: false,
            sameSite: SameSite::Strict,
            path: '/',
            domain: null,
            partitioned: false,
            signer: $signer,
            gcProbability: 100,
            idBytes: 16,
        );

        self::assertSame('__Host-session', $options->cookieName);
        self::assertSame(3600, $options->cookieLifetime);
        self::assertSame($signer, $options->signer);
        self::assertFalse($options->httpOnly);
        self::assertSame(SameSite::Strict, $options->sameSite);
        self::assertSame(16, $options->idBytes);
    }

    #[Test]
    public function itRejectsInvalidCookieName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(cookieName: 'bad name');
    }

    #[Test]
    public function itRejectsNegativeCookieLifetime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(cookieLifetime: -1);
    }

    #[Test]
    public function itRejectsNonPositiveIdleTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(idleTimeout: 0);
    }

    #[Test]
    public function itRejectsIdleTimeoutAboveAbsoluteTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(idleTimeout: 120, absoluteTimeout: 60);
    }

    #[Test]
    public function itRejectsInvalidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(path: 'app');
    }

    #[Test]
    public function itRejectsInvalidDomain(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(domain: 'bad domain');
    }

    #[Test]
    public function itRejectsSameSiteNoneWithoutSecure(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(secure: false, sameSite: SameSite::None);
    }

    #[Test]
    public function itRejectsProbabilityOutsideRange(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(gcProbability: 101);
    }

    #[Test]
    public function itRejectsSmallIdBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(idBytes: 8);
    }

    #[Test]
    public function itRejectsLargeIdBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(idBytes: 65);
    }

    #[Test]
    public function itRejectsInvalidHostPrefixOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(cookieName: '__Host-session', domain: 'example.com');
    }

    #[Test]
    public function itRejectsInvalidSecurePrefixOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionOptions(cookieName: '__Secure-session', secure: false);
    }
}
