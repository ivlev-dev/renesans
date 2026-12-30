<?php

declare(strict_types=1);

namespace Renesans\RateLimit\Tests;

use Closure;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\RateLimit\CallableKeyResolver;
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitException;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitMiddlewareOptions;
use Renesans\RateLimit\RateLimitResult;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimiter;
use Renesans\RateLimit\UserOrIpKeyResolver;

final class RateLimitMiddlewareTest extends TestCase
{
    private function limiter(int $now = 120): RateLimiter
    {
        return new RateLimiter(
            new InMemoryRateLimitStore(),
            static fn (): int => $now,
        );
    }

    /**
     * @param array<string, mixed> $serverParams
     * @param array<string, mixed> $headers
     */
    private function request(
        string $method = 'GET',
        array $serverParams = ['REMOTE_ADDR' => '203.0.113.5'],
        array $headers = [],
    ): ServerRequest {
        return new ServerRequest($method, '/login', $headers, null, '1.1', $serverParams);
    }

    private function handler(ResponseInterface $response, ?Closure $onHandle = null): RequestHandlerInterface
    {
        return new class ($response, $onHandle) implements RequestHandlerInterface {
            public function __construct(
                private readonly ResponseInterface $response,
                private readonly ?Closure $onHandle,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if ($this->onHandle !== null) {
                    ($this->onHandle)($request);
                }

                return $this->response;
            }
        };
    }

    #[Test]
    public function allowedRequestAddsHeadersAndPreservesResponse(): void
    {
        $now = 120;
        $limiter = new RateLimiter(
            new InMemoryRateLimitStore(),
            static function () use (&$now): int {
                return $now;
            },
        );
        $middleware = new RateLimitMiddleware($limiter, new RateLimitRule('login', 2, 60));
        $handler = $this->handler(new Response(201, ['X-Existing' => 'yes'], 'ok'));
        $request = $this->request();

        $first = $middleware->process($request, $handler);

        self::assertSame(201, $first->getStatusCode());
        self::assertSame('ok', (string) $first->getBody());
        self::assertSame('yes', $first->getHeaderLine('X-Existing'));
        self::assertSame('2', $first->getHeaderLine('RateLimit-Limit'));
        self::assertSame('1', $first->getHeaderLine('RateLimit-Remaining'));
        self::assertSame('180', $first->getHeaderLine('RateLimit-Reset'));
        self::assertFalse($first->hasHeader('Retry-After'));
        self::assertFalse($first->hasHeader('X-RateLimit-Limit'));

        $now = 130;
        $second = $middleware->process($request, $handler);
        self::assertSame(201, $second->getStatusCode());
        self::assertSame('0', $second->getHeaderLine('RateLimit-Remaining'));
    }

    #[Test]
    public function exceededRequestReturns429WithRetryAfter(): void
    {
        $middleware = new RateLimitMiddleware($this->limiter(), new RateLimitRule('login', 1, 60));
        $calls = 0;
        $handler = $this->handler(
            new Response(200, ['X-Existing' => 'yes'], 'ok'),
            static function () use (&$calls): void {
                $calls++;
            },
        );
        $request = $this->request();

        $allowed = $middleware->process($request, $handler);
        self::assertSame(200, $allowed->getStatusCode());
        self::assertSame(1, $calls);

        $exceeded = $middleware->process($request, $handler);
        self::assertSame(429, $exceeded->getStatusCode());
        self::assertSame(1, $calls);
        self::assertSame('Too Many Requests', (string) $exceeded->getBody());
        self::assertSame('text/plain; charset=utf-8', $exceeded->getHeaderLine('Content-Type'));
        self::assertSame('1', $exceeded->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $exceeded->getHeaderLine('RateLimit-Remaining'));
        self::assertSame('180', $exceeded->getHeaderLine('RateLimit-Reset'));
        self::assertSame('60', $exceeded->getHeaderLine('Retry-After'));
        self::assertFalse($exceeded->hasHeader('X-Existing'));
    }

    #[Test]
    public function customExceededCallbackAddsHeadersAndPreservesResponse(): void
    {
        $capturedResult = null;
        $capturedRequest = null;
        $middleware = new RateLimitMiddleware(
            $this->limiter(),
            new RateLimitRule('login', 1, 60),
            null,
            static function (ServerRequestInterface $request, RateLimitResult $result) use (&$capturedResult, &$capturedRequest): ResponseInterface {
                $capturedRequest = $request;
                $capturedResult = $result;

                return new Response(429, ['Content-Type' => 'application/json', 'X-Custom' => '1'], '{"error":"slow-down"}');
            },
        );
        $request = $this->request();
        $handler = $this->handler(new Response(200, [], 'ok'));

        self::assertSame(200, $middleware->process($request, $handler)->getStatusCode());
        $exceeded = $middleware->process($request, $handler);

        self::assertSame($request, $capturedRequest);
        self::assertInstanceOf(RateLimitResult::class, $capturedResult);
        self::assertFalse($capturedResult->isAllowed());
        self::assertSame('rate_limit:login:203.0.113.5', $capturedResult->key);
        self::assertSame(429, $exceeded->getStatusCode());
        self::assertSame('application/json', $exceeded->getHeaderLine('Content-Type'));
        self::assertSame('1', $exceeded->getHeaderLine('X-Custom'));
        self::assertSame('{"error":"slow-down"}', (string) $exceeded->getBody());
        self::assertSame('60', $exceeded->getHeaderLine('Retry-After'));
        self::assertSame('1', $exceeded->getHeaderLine('RateLimit-Limit'));
    }

    #[Test]
    public function optionsSupportLegacyHeadersKeyPrefixAndExceededHandler(): void
    {
        $captured = null;
        $options = new RateLimitMiddlewareOptions(
            includeLegacyHeaders: true,
            keyPrefix: 'custom:',
            onExceeded: static function (ServerRequestInterface $request, RateLimitResult $result) use (&$captured): ResponseInterface {
                $captured = $result;

                return new Response(429, ['X-Option' => 'used'], 'limited');
            },
        );
        $middleware = new RateLimitMiddleware(
            $this->limiter(),
            new RateLimitRule('login', 1, 60),
            static fn (ServerRequestInterface $request): string => (string) $request->getAttribute('account', 'anonymous'),
            null,
            $options,
        );
        $request = $this->request()->withAttribute('account', 'account-7');
        $handler = $this->handler(new Response(200, [], 'ok'));

        $allowed = $middleware->process($request, $handler);
        self::assertSame('1', $allowed->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $allowed->getHeaderLine('RateLimit-Remaining'));
        self::assertSame('180', $allowed->getHeaderLine('RateLimit-Reset'));
        self::assertSame('1', $allowed->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame('0', $allowed->getHeaderLine('X-RateLimit-Remaining'));
        self::assertSame('180', $allowed->getHeaderLine('X-RateLimit-Reset'));

        $exceeded = $middleware->process($request, $handler);
        self::assertSame(429, $exceeded->getStatusCode());
        self::assertSame('used', $exceeded->getHeaderLine('X-Option'));
        self::assertInstanceOf(RateLimitResult::class, $captured);
        self::assertSame('custom:login:account-7', $captured->key);
        self::assertSame('60', $exceeded->getHeaderLine('Retry-After'));
        self::assertSame('1', $exceeded->getHeaderLine('X-RateLimit-Limit'));
    }

    #[Test]
    public function rejectedRuleStopsProcessingRemainingBuckets(): void
    {
        $now = 120;
        $store = new InMemoryRateLimitStore();
        $limiter = new RateLimiter($store, static function () use (&$now): int {
            return $now;
        });
        $middleware = new RateLimitMiddleware($limiter, [
            new RateLimitRule('short', 1, 60),
            new RateLimitRule('long', 5, 60),
        ]);
        $handler = $this->handler(new Response(200, [], 'ok'));
        $request = $this->request();

        self::assertSame(200, $middleware->process($request, $handler)->getStatusCode());
        $longAfterFirst = $limiter->check('rate_limit:long:203.0.113.5', 5, 60);
        self::assertSame(1, $longAfterFirst->used);

        $firstRejected = $middleware->process($request, $handler);
        self::assertSame(429, $firstRejected->getStatusCode());
        $secondRejected = $middleware->process($request, $handler);
        self::assertSame(429, $secondRejected->getStatusCode());

        $longAfterRejects = $limiter->check('rate_limit:long:203.0.113.5', 5, 60);
        self::assertSame(1, $longAfterRejects->used);
        self::assertSame(4, $longAfterRejects->remaining);
    }

    #[Test]
    public function multipleRulesAreAllEvaluatedAndLimitingRuleHeadersAreUsed(): void
    {
        $middleware = new RateLimitMiddleware($this->limiter(), [
            new RateLimitRule('short', 2, 60),
            new RateLimitRule('long', 5, 60),
        ]);
        $calls = 0;
        $handler = $this->handler(
            new Response(200, [], 'ok'),
            static function () use (&$calls): void {
                $calls++;
            },
        );
        $request = $this->request();

        $first = $middleware->process($request, $handler);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('2', $first->getHeaderLine('RateLimit-Limit'));
        self::assertSame('1', $first->getHeaderLine('RateLimit-Remaining'));

        $second = $middleware->process($request, $handler);
        self::assertSame(200, $second->getStatusCode());
        self::assertSame('2', $second->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $second->getHeaderLine('RateLimit-Remaining'));

        $third = $middleware->process($request, $handler);
        self::assertSame(429, $third->getStatusCode());
        self::assertSame('2', $third->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $third->getHeaderLine('RateLimit-Remaining'));
        self::assertSame('60', $third->getHeaderLine('Retry-After'));
        self::assertSame(2, $calls);

    }

    #[Test]
    public function callableRuleCanReturnNullSingleRuleOrList(): void
    {
        $ruleResolver = static function (ServerRequestInterface $request): RateLimitRule|array|null {
            $mode = $request->getAttribute('mode');

            if ($mode === 'skip') {
                return null;
            }

            if ($mode === 'single') {
                return new RateLimitRule('single', 1, 60);
            }

            return [new RateLimitRule('a', 1, 60), new RateLimitRule('b', 2, 60)];
        };
        $middleware = new RateLimitMiddleware($this->limiter(), $ruleResolver);
        $handler = $this->handler(new Response(200, ['X-Response' => '1'], 'ok'));

        $skipped = $middleware->process($this->request()->withAttribute('mode', 'skip'), $handler);
        self::assertSame(200, $skipped->getStatusCode());
        self::assertFalse($skipped->hasHeader('RateLimit-Limit'));

        $single = $middleware->process($this->request()->withAttribute('mode', 'single'), $handler);
        self::assertSame(200, $single->getStatusCode());
        self::assertSame('1', $single->getHeaderLine('RateLimit-Limit'));
        $singleExceeded = $middleware->process($this->request()->withAttribute('mode', 'single'), $handler);
        self::assertSame(429, $singleExceeded->getStatusCode());

        $listed = $middleware->process($this->request()->withAttribute('mode', 'list'), $handler);
        self::assertSame(200, $listed->getStatusCode());
        self::assertSame('1', $listed->getHeaderLine('RateLimit-Limit'));
    }

    #[Test]
    public function invalidCallableRuleResultThrowsException(): void
    {
        $middleware = new RateLimitMiddleware(
            $this->limiter(),
            static fn (ServerRequestInterface $request): string => 'invalid',
        );

        $this->expectException(InvalidRateLimitException::class);
        $middleware->process($this->request(), $this->handler(new Response(200)));
    }

    #[Test]
    public function invalidExceededCallbackResultThrowsException(): void
    {
        $middleware = new RateLimitMiddleware(
            $this->limiter(),
            new RateLimitRule('login', 1, 60, RateLimitAlgorithm::FixedWindow),
            null,
            static fn (ServerRequestInterface $request, RateLimitResult $result): string => 'invalid',
        );
        $handler = $this->handler(new Response(200));
        $middleware->process($this->request(), $handler);

        $this->expectException(RateLimitException::class);
        $middleware->process($this->request(), $handler);
    }

    #[Test]
    public function defaultResolverUsesRemoteAddrAndIgnoresForwardedHeaders(): void
    {
        $middleware = new RateLimitMiddleware($this->limiter(), new RateLimitRule('login', 1, 60));
        $handler = $this->handler(new Response(200, [], 'ok'));

        $first = $middleware->process(
            $this->request('GET', ['REMOTE_ADDR' => '10.0.0.1'], ['X-Forwarded-For' => '198.51.100.1']),
            $handler,
        );
        self::assertSame(200, $first->getStatusCode());

        $second = $middleware->process(
            $this->request('GET', ['REMOTE_ADDR' => '10.0.0.1'], ['X-Forwarded-For' => '198.51.100.2']),
            $handler,
        );
        self::assertSame(429, $second->getStatusCode());

        $otherClient = $middleware->process(
            $this->request('GET', ['REMOTE_ADDR' => '10.0.0.2'], ['X-Forwarded-For' => '198.51.100.1']),
            $handler,
        );
        self::assertSame(200, $otherClient->getStatusCode());
    }

    #[Test]
    public function trustedProxyResolverUsesForwardedForOnlyForTrustedProxies(): void
    {
        $middleware = new RateLimitMiddleware(
            $this->limiter(),
            new RateLimitRule('login', 1, 60),
            new ClientIpKeyResolver(['10.0.0.1', '10.0.0.2']),
        );
        $handler = $this->handler(new Response(200, [], 'ok'));

        $clientA1 = $middleware->process(
            $this->request('GET', ['REMOTE_ADDR' => '10.0.0.1'], ['X-Forwarded-For' => '198.51.100.1, 10.0.0.2']),
            $handler,
        );
        self::assertSame(200, $clientA1->getStatusCode());

        $clientA2 = $middleware->process(
            $this->request('GET', ['REMOTE_ADDR' => '10.0.0.1'], ['X-Forwarded-For' => '198.51.100.1']),
            $handler,
        );
        self::assertSame(429, $clientA2->getStatusCode());

        $clientB = $middleware->process(
            $this->request('GET', ['REMOTE_ADDR' => '10.0.0.1'], ['X-Forwarded-For' => '198.51.100.2']),
            $handler,
        );
        self::assertSame(200, $clientB->getStatusCode());

        $untrusted = $middleware->process(
            $this->request('GET', ['REMOTE_ADDR' => '10.0.0.9'], ['X-Forwarded-For' => '198.51.100.3']),
            $handler,
        );
        self::assertSame(200, $untrusted->getStatusCode());

        $untrustedAgain = $middleware->process(
            $this->request('GET', ['REMOTE_ADDR' => '10.0.0.9'], ['X-Forwarded-For' => '198.51.100.4']),
            $handler,
        );
        self::assertSame(429, $untrustedAgain->getStatusCode());
    }

    #[Test]
    public function keyResolversHandleMissingAddressUsersAndCustomCallables(): void
    {
        $ipResolver = new ClientIpKeyResolver();
        self::assertSame('unknown', $ipResolver->resolve($this->request('GET', [])));
        self::assertSame(
            '198.51.100.9',
            (new ClientIpKeyResolver(['10.0.0.1']))->resolve(
                $this->request('GET', ['REMOTE_ADDR' => '10.0.0.1'], ['X-Real-IP' => '198.51.100.9']),
            ),
        );

        $userOrIp = new UserOrIpKeyResolver();
        self::assertSame(
            'user:42',
            $userOrIp->resolve($this->request()->withAttribute('user_id', '42')),
        );
        self::assertSame('203.0.113.5', $userOrIp->resolve($this->request()));

        $customUser = new UserOrIpKeyResolver(static fn (ServerRequestInterface $request): ?string => $request->getAttribute('uid'));
        self::assertSame(
            'user:u-9',
            $customUser->resolve($this->request()->withAttribute('uid', 'u-9')),
        );

        $callable = new CallableKeyResolver(static fn (ServerRequestInterface $request): string => (string) $request->getAttribute('key', 'k'));
        self::assertSame('abc', $callable->resolve($this->request()->withAttribute('key', 'abc')));

        $middleware = new RateLimitMiddleware(
            $this->limiter(),
            new RateLimitRule('login', 1, 60),
            static fn (ServerRequestInterface $request): string => (string) $request->getAttribute('account'),
        );
        $handler = $this->handler(new Response(200));

        self::assertSame(200, $middleware->process($this->request()->withAttribute('account', 'a'), $handler)->getStatusCode());
        self::assertSame(200, $middleware->process($this->request()->withAttribute('account', 'b'), $handler)->getStatusCode());
        self::assertSame(429, $middleware->process($this->request()->withAttribute('account', 'a'), $handler)->getStatusCode());
    }

    #[Test]
    public function emptyResolverKeyThrowsException(): void
    {
        $middleware = new RateLimitMiddleware(
            $this->limiter(),
            new RateLimitRule('login', 1, 60),
            new class () implements \Renesans\RateLimit\RateLimitKeyResolverInterface {
                public function resolve(ServerRequestInterface $request): string
                {
                    return '   ';
                }
            },
        );

        $this->expectException(InvalidRateLimitException::class);
        $middleware->process($this->request(), $this->handler(new Response(200)));
    }

    #[Test]
    public function skipOptionsOptionBypassesLimiting(): void
    {
        $middleware = new RateLimitMiddleware(
            $this->limiter(),
            new RateLimitRule('login', 1, 60),
            null,
            null,
            new RateLimitMiddlewareOptions(skipOptions: true),
        );
        $handler = $this->handler(new Response(204, [], ''));

        $first = $middleware->process($this->request('OPTIONS'), $handler);
        self::assertSame(204, $first->getStatusCode());
        self::assertFalse($first->hasHeader('RateLimit-Limit'));

        $second = $middleware->process($this->request('OPTIONS'), $handler);
        self::assertSame(204, $second->getStatusCode());

        $get = $middleware->process($this->request('GET'), $handler);
        self::assertSame(204, $get->getStatusCode());
        self::assertSame('1', $get->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $get->getHeaderLine('RateLimit-Remaining'));
    }

    #[Test]
    public function skipOptionsMatchesMethodCaseInsensitively(): void
    {
        $middleware = new RateLimitMiddleware(
            $this->limiter(),
            new RateLimitRule('login', 1, 60),
            null,
            null,
            new RateLimitMiddlewareOptions(skipOptions: true),
        );
        $handler = $this->handler(new Response(204, [], ''));

        $response = $middleware->process($this->request('options'), $handler);
        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($response->hasHeader('RateLimit-Limit'));
    }

    #[Test]
    public function optionsRequestsAreLimitedByDefault(): void
    {
        $middleware = new RateLimitMiddleware($this->limiter(), new RateLimitRule('login', 1, 60));
        $handler = $this->handler(new Response(204, [], ''));

        self::assertSame(204, $middleware->process($this->request('OPTIONS'), $handler)->getStatusCode());
        self::assertSame(429, $middleware->process($this->request('OPTIONS'), $handler)->getStatusCode());
    }
}
