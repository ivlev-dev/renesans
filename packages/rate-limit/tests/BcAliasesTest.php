<?php

declare(strict_types=1);

namespace Renesans\RateLimit\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\RateLimit\ClientIpRateLimitKeyResolver;
use Renesans\Security\ClientIpResolver;

final class BcAliasesTest extends TestCase
{
    #[Test]
    public function legacyRateLimitKeyResolverFqcnRemainsAvailable(): void
    {
        self::assertTrue(class_exists('Renesans\\Security\\ClientIpRateLimitKeyResolver'));
        self::assertTrue(class_exists(ClientIpRateLimitKeyResolver::class));

        $resolver = new ClientIpResolver(['10.0.0.0/8']);
        $legacy = new \Renesans\Security\ClientIpRateLimitKeyResolver($resolver);

        self::assertInstanceOf(ClientIpRateLimitKeyResolver::class, $legacy);
        self::assertSame(
            '203.0.113.5',
            $legacy->resolve(new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '203.0.113.5'])),
        );

        $native = new ClientIpRateLimitKeyResolver($resolver);
        self::assertInstanceOf(\Renesans\Security\ClientIpRateLimitKeyResolver::class, $native);
    }
}
