<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\Security\ClientIpResolver;
use Renesans\Security\ContentSecurityPolicy;
use Renesans\Security\CspBuilder;
use Renesans\Security\CspNonce;
use Renesans\Security\ForwardedHeader;
use Renesans\Security\InvalidSecurityHeaderException;
use Renesans\Security\PermissionsPolicy;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\SecurityHeadersOptions;
use Renesans\Security\TrustedProxies;
use Renesans\Security\TrustedProxy;

final class SecurityOptimizationTest extends TestCase
{
    private function handler(Response $response): RequestHandlerInterface
    {
        return new class ($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }

    public function testCspToStringCacheIsInvalidatedByNonceMutation(): void
    {
        $policy = (new ContentSecurityPolicy())
            ->directive('script-src', "'self'")
            ->directive('default-src', "'self'");

        self::assertSame("script-src 'self'; default-src 'self'", $policy->toString());

        $nonce = $policy->addNonce('script-src');

        self::assertSame($nonce, $policy->getNonce());
        self::assertSame(
            "script-src 'self' 'nonce-" . $nonce . "'; default-src 'self'",
            $policy->toString(),
        );
        self::assertSame($policy->toString(), (string) $policy);
    }

    public function testCspFromStringHandlesDuplicatesAndEmptySegments(): void
    {
        $policy = ContentSecurityPolicy::fromString(
            " default-src 'self';; img-src data: ; default-src 'none' ; ",
        );

        self::assertSame("default-src 'none'; img-src data:", $policy->toString());
        self::assertSame('', ContentSecurityPolicy::fromString('  ')->toString());
    }

    public function testCspRejectsControlAndMalformedQuotedValuesOnCachedPaths(): void
    {
        $policy = (new ContentSecurityPolicy())->directive('script-src', ["'self'", "'nonce-abc='"]);

        self::assertSame("script-src 'self' 'nonce-abc='", $policy->toString());

        foreach (["'self' 'unsafe-inline'", "a\tb", "'", "'not-valid-value!'"] as $value) {
            try {
                $policy->addDirectiveValue('script-src', $value);
                self::fail('Expected exception for ' . $value);
            } catch (InvalidSecurityHeaderException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testPermissionsPolicyCacheAndValidationEdges(): void
    {
        $policy = (new PermissionsPolicy([
            'geolocation' => ['self', 'https://Example.COM'],
            'camera' => 'none',
            'microphone' => '  self  ',
            'fullscreen' => '(*)',
            'payment' => ["'*'"],
        ]));

        self::assertSame(
            'geolocation=(self "https://Example.COM"), camera=(), microphone=(self), fullscreen=*, payment=*',
            $policy->toString(),
        );

        $parsed = PermissionsPolicy::fromString('camera=(), geolocation=(self "https://example.com")');
        self::assertSame('camera=(), geolocation=(self "https://example.com")', $parsed->toString());
        self::assertSame('()', PermissionsPolicy::fromString('camera=()')->getFeatures()['camera'] ?? null);
        self::assertSame('*', PermissionsPolicy::fromString('fullscreen=(*)')->getFeatures()['fullscreen'] ?? null);
        self::assertSame('geolocation=(self)', PermissionsPolicy::fromString("geolocation=('self')")->toString());

        foreach (['camera=(self)extra', 'camera=(self,)', 'camera=(self)(x)'] as $header) {
            try {
                PermissionsPolicy::fromString($header);
                self::fail('Expected exception for ' . $header);
            } catch (InvalidSecurityHeaderException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTrustedProxyMaskEdgesAndBinaryContainment(): void
    {
        $v4all = TrustedProxy::fromString('0.0.0.0/0');
        self::assertTrue($v4all->contains('127.0.0.1'));
        self::assertFalse($v4all->contains('::1'));
        self::assertTrue($v4all->containsBinary((string) @inet_pton('127.0.0.1')));

        $v6all = TrustedProxy::fromString('::/0');
        self::assertTrue($v6all->contains('2001:db8::1'));
        self::assertFalse($v6all->contains('192.0.2.1'));

        $v6full = TrustedProxy::fromString('2001:db8::1/128');
        self::assertTrue($v6full->contains('2001:0db8:0:0:0:0:0:1'));
        self::assertFalse($v6full->contains('2001:db8::2'));

        $mapped = TrustedProxy::fromString('::ffff:192.0.2.0/120');
        self::assertTrue($mapped->contains('::ffff:192.0.2.10'));
        self::assertFalse($mapped->contains('::ffff:192.0.3.10'));

        $proxies = new TrustedProxies(['10.0.0.0/8', '2001:db8::/32'], ['10.0.0.9', '2001:db8::9']);
        self::assertTrue($proxies->isTrusted('10.0.0.1'));
        self::assertTrue($proxies->isTrusted('10.0.0.1'));
        self::assertFalse($proxies->isTrusted('10.0.0.9'));
        self::assertTrue($proxies->isTrusted('2001:db8::1'));
        self::assertFalse($proxies->isTrusted('2001:db8::9'));
        self::assertFalse($proxies->isTrusted('not-an-ip'));
        self::assertFalse($proxies->isTrusted('not-an-ip'));
        self::assertFalse((new TrustedProxies())->isTrusted('10.0.0.1'));
    }

    public function testForwardedEmptyQuotedAndEscapedValues(): void
    {
        $elements = ForwardedHeader::parse('for="192.0.2.1";ext="";proto="https";host="example.com"');

        self::assertCount(1, $elements);
        self::assertSame('192.0.2.1', $elements[0]->forIp());
        self::assertSame('https', $elements[0]->proto);
        self::assertSame('example.com', $elements[0]->host);
        self::assertNull(ForwardedHeader::tryParse('for="192.0.2.1"extra'));
        self::assertNull(ForwardedHeader::tryParse('for=192.0.2.1;foo="bad\\"'));
        self::assertSame([], ForwardedHeader::parse(" \t "));
    }

    public function testClientIpResolverLongChainAndMappedTrustedHop(): void
    {
        $proxies = new TrustedProxies(['10.0.0.0/8', '2001:db8::/32']);
        $resolver = new ClientIpResolver($proxies);
        $hops = [];

        for ($i = 1; $i <= 30; $i++) {
            $hops[] = '10.0.0.' . $i;
        }

        $hops[] = '203.0.113.90';
        $request = new ServerRequest(
            'GET',
            new Uri('/'),
            ['X-Forwarded-For' => implode(', ', $hops)],
            null,
            '1.1',
            ['REMOTE_ADDR' => '::ffff:10.0.0.2'],
        );

        self::assertSame('203.0.113.90', $resolver->clientIp($request));

        $realIp = new ServerRequest(
            'GET',
            new Uri('/'),
            ['X-Real-IP' => '[2001:db8::7]:443', 'X-Forwarded-For' => '   '],
            null,
            '1.1',
            ['REMOTE_ADDR' => '10.0.0.2'],
        );

        self::assertSame('10.0.0.2', $resolver->clientIp($realIp));
        $realIpResolver = new ClientIpResolver($proxies, ClientIpResolver::HEADER_X_REAL_IP);
        self::assertSame('2001:db8::7', $realIpResolver->clientIp($realIp));
    }

    public function testMiddlewareFastPathPreservesCustomOverrideAndHstsCustomHeader(): void
    {
        $request = new ServerRequest(
            'GET',
            new Uri('http://example.com/'),
            [],
            null,
            '1.1',
            ['REMOTE_ADDR' => '203.0.113.10'],
        );

        $options = new SecurityHeadersOptions(
            csp: "default-src 'self'",
            hsts: false,
            customHeaders: [
                'Content-Security-Policy' => "default-src 'none'",
                'Strict-Transport-Security' => 'max-age=1',
                'X-Custom' => ['one', 'two'],
            ],
        );
        $response = new Response(200, [
            'X-Frame-Options' => 'SAMEORIGIN',
            'Set-Cookie' => ['a=1', 'b=2'],
        ], 'body');

        $result = (new SecurityHeadersMiddleware($options))->process($request, $this->handler($response));

        self::assertSame("default-src 'none'", $result->getHeaderLine('Content-Security-Policy'));
        self::assertSame('max-age=1', $result->getHeaderLine('Strict-Transport-Security'));
        self::assertSame('SAMEORIGIN', $result->getHeaderLine('X-Frame-Options'));
        self::assertSame(['one', 'two'], $result->getHeader('X-Custom'));
        self::assertSame(['a=1', 'b=2'], $result->getHeader('Set-Cookie'));
        self::assertSame('body', (string) $result->getBody());

        $override = new SecurityHeadersMiddleware(new SecurityHeadersOptions(
            csp: CspBuilder::strict(),
            overrideExisting: true,
        ));
        $replaced = $override->process($request, $this->handler($response));

        self::assertStringContainsString("default-src 'self'", $replaced->getHeaderLine('Content-Security-Policy'));
        self::assertSame('DENY', $replaced->getHeaderLine('X-Frame-Options'));
        self::assertSame(200, $replaced->getStatusCode());
    }

    public function testMiddlewareNonceOnlyWhenDirectivesConfigured(): void
    {
        $policy = CspBuilder::strict();
        $middleware = new SecurityHeadersMiddleware(new SecurityHeadersOptions(csp: $policy));
        $handler = new class () implements RequestHandlerInterface {
            public ?string $captured = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->captured = SecurityHeadersMiddleware::nonceFromRequest($request);

                return new Response(200);
            }
        };

        $result = $middleware->process(
            new ServerRequest('GET', new Uri('https://example.com/'), [], null, '1.1', ['REMOTE_ADDR' => '203.0.113.10']),
            $handler,
        );

        self::assertNull($handler->captured);
        self::assertStringNotContainsString("'nonce-", $result->getHeaderLine('Content-Security-Policy'));
        self::assertNull($policy->getNonce());

        $generated = CspNonce::generate();
        self::assertSame(1, preg_match('/^[A-Za-z0-9+\/]+=*$/', $generated->value));
    }
}
