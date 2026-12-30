<?php

declare(strict_types=1);

namespace Renesans\RateLimit\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimiter;

final class ClientIpKeyResolverTest extends TestCase
{
    /**
     * @param array<string, mixed> $serverParams
     * @param array<string, mixed> $headers
     */
    private function request(array $serverParams, array $headers = []): ServerRequest
    {
        return new ServerRequest('GET', '/', $headers, null, '1.1', $serverParams);
    }

    #[Test]
    public function untrustedRemoteIgnoresForwardedHeaders(): void
    {
        $resolver = new ClientIpKeyResolver(['10.0.0.1']);

        self::assertSame(
            '203.0.113.5',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '203.0.113.5'],
                ['X-Forwarded-For' => '198.51.100.1', 'X-Real-IP' => '198.51.100.2'],
            )),
        );
    }

    #[Test]
    public function trustedProxyWalksForwardedChainFromRightToLeft(): void
    {
        $resolver = new ClientIpKeyResolver(['10.0.0.0/8']);

        self::assertSame(
            '203.0.113.9',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                ['X-Forwarded-For' => '198.51.100.7, 10.0.0.5, 203.0.113.9'],
            )),
        );

        self::assertSame(
            '203.0.113.9',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                ['X-Forwarded-For' => '1.1.1.1, 203.0.113.9, 10.0.0.5'],
            )),
        );

        self::assertSame(
            '10.0.0.4',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                ['X-Forwarded-For' => '10.0.0.4, 10.0.0.5'],
            )),
        );
    }

    #[Test]
    public function spoofedForwardedForPrefixDoesNotBypassRateLimit(): void
    {
        $now = 120;
        $middleware = new RateLimitMiddleware(
            new RateLimiter(
                new InMemoryRateLimitStore(),
                static function () use (&$now): int {
                    return $now;
                },
            ),
            new RateLimitRule('login', 1, 60),
            new ClientIpKeyResolver(['10.0.0.1']),
        );
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };

        $first = $middleware->process(
            $this->request(
                ['REMOTE_ADDR' => '10.0.0.1'],
                ['X-Forwarded-For' => '198.51.100.10, 203.0.113.5'],
            ),
            $handler,
        );
        self::assertSame(200, $first->getStatusCode());

        $spoofed = $middleware->process(
            $this->request(
                ['REMOTE_ADDR' => '10.0.0.1'],
                ['X-Forwarded-For' => '198.51.100.99, 203.0.113.5'],
            ),
            $handler,
        );
        self::assertSame(429, $spoofed->getStatusCode());
    }

    #[Test]
    public function invalidChainEntriesAndConflictingHeadersFailClosed(): void
    {
        $resolver = new ClientIpKeyResolver(['10.0.0.2', '10.0.0.5']);

        self::assertSame(
            '10.0.0.2',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                ['X-Forwarded-For' => 'not-an-ip, 203.0.113.7, 10.0.0.5'],
            )),
        );

        self::assertSame(
            '10.0.0.2',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                [
                    'X-Forwarded-For' => ['198.51.100.1, 10.0.0.5', '203.0.113.8:12345'],
                    'X-Real-IP' => '198.51.100.9',
                ],
            )),
        );

        self::assertSame(
            '203.0.113.8',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                ['X-Forwarded-For' => ['198.51.100.1, 10.0.0.5', '203.0.113.8:12345']],
            )),
        );

        self::assertSame(
            '2001:db8::3',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                ['X-Forwarded-For' => '[2001:db8::3]:443, 10.0.0.2'],
            )),
        );

        self::assertSame(
            '10.0.0.2',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                ['X-Forwarded-For' => '   , not-an-ip', 'X-Real-IP' => '203.0.113.6'],
            )),
        );

        self::assertSame(
            '10.0.0.2',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                ['X-Real-IP' => 'not-an-ip'],
            )),
        );

        $forwarded = new ClientIpKeyResolver(['10.0.0.0/8'], \Renesans\Security\ClientIpResolver::HEADER_FORWARDED);
        self::assertSame(
            '203.0.113.9',
            $forwarded->resolve($this->request(
                ['REMOTE_ADDR' => '10.0.0.2'],
                ['Forwarded' => 'for=203.0.113.9', 'X-Forwarded-For' => '198.51.100.1'],
            )),
        );
    }

    #[Test]
    public function remoteAddressIsNormalizedAndMappedIpv4MatchesTrustedProxy(): void
    {
        $resolver = new ClientIpKeyResolver(['10.0.0.0/8']);

        self::assertSame(
            '203.0.113.30',
            $resolver->resolve($this->request(
                ['REMOTE_ADDR' => '::ffff:10.0.0.5'],
                ['X-Forwarded-For' => '203.0.113.30'],
            )),
        );

        self::assertSame(
            'unknown',
            $resolver->resolve($this->request(['REMOTE_ADDR' => 'not-an-ip'])),
        );

        self::assertSame(
            'unknown',
            $resolver->resolve($this->request([])),
        );
    }

    #[Test]
    public function invalidTrustedProxyEntriesAreRejected(): void
    {
        foreach ([['not-an-ip'], ['10.0.0.0/33'], ['2001:db8::/129'], ['10.0.0.0/8/8']] as $proxies) {
            try {
                new ClientIpKeyResolver($proxies);
                self::fail('Expected InvalidRateLimitException');
            } catch (InvalidRateLimitException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
