<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Security\ClientIpResolver;
use Renesans\Security\ContentSecurityPolicy;
use Renesans\Security\CspBuilder;
use Renesans\Security\CspNonce;
use Renesans\Security\CrossOriginEmbedderPolicy;
use Renesans\Security\FrameOption;
use Renesans\Security\PermissionsPolicy;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\SecurityHeadersOptions;
use Renesans\Security\TrustedProxies;

final class SecurityHeadersMiddlewareTest extends TestCase
{
    /**
     * @param array<string, mixed> $serverParams
     * @param array<string, mixed> $headers
     */
    private function request(
        string $uri = 'https://example.com/dashboard',
        array $serverParams = ['REMOTE_ADDR' => '203.0.113.10'],
        array $headers = [],
    ): ServerRequest {
        return new ServerRequest('GET', $uri, $headers, null, '1.1', $serverParams);
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface|null $onHandle
     */
    private function handler(ResponseInterface $response, ?callable $onHandle = null): RequestHandlerInterface
    {
        return new class ($response, $onHandle) implements RequestHandlerInterface {
            public function __construct(
                private readonly ResponseInterface $response,
                private readonly mixed $onHandle,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if (is_callable($this->onHandle)) {
                    return ($this->onHandle)($request);
                }

                return $this->response;
            }
        };
    }

    public function testDefaultHeadersOnHttpsRequestAreAppliedAndResponseIsPreserved(): void
    {
        $response = new Response(
            201,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                'Set-Cookie' => ['a=1; Path=/; HttpOnly', 'b=2; Path=/; HttpOnly'],
                'Server' => 'TestServer',
                'X-Powered-By' => 'PHP',
            ],
            '<h1>Created</h1>',
        );
        $middleware = new SecurityHeadersMiddleware();
        $result = $middleware->process($this->request(), $this->handler($response));

        self::assertSame(201, $result->getStatusCode());
        self::assertSame('<h1>Created</h1>', (string) $result->getBody());
        self::assertSame('text/html; charset=utf-8', $result->getHeaderLine('Content-Type'));
        self::assertSame(['a=1; Path=/; HttpOnly', 'b=2; Path=/; HttpOnly'], $result->getHeader('Set-Cookie'));
        self::assertFalse($result->hasHeader('Server'));
        self::assertFalse($result->hasHeader('X-Powered-By'));

        self::assertSame('max-age=31536000; includeSubDomains', $result->getHeaderLine('Strict-Transport-Security'));
        self::assertSame('nosniff', $result->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('DENY', $result->getHeaderLine('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $result->getHeaderLine('Referrer-Policy'));
        self::assertSame('same-origin', $result->getHeaderLine('Cross-Origin-Opener-Policy'));
        self::assertSame('same-origin', $result->getHeaderLine('Cross-Origin-Resource-Policy'));
        self::assertSame('0', $result->getHeaderLine('X-XSS-Protection'));
        self::assertFalse($result->hasHeader('Cross-Origin-Embedder-Policy'));
        self::assertFalse($result->hasHeader('Content-Security-Policy'));
        self::assertFalse($result->hasHeader('Permissions-Policy'));
    }

    public function testHstsOnHttpRequestByDefaultAndWithHstsAlwaysAndPreload(): void
    {
        $response = new Response(200, [], 'ok');
        $httpRequest = $this->request('http://example.com/');
        $middleware = new SecurityHeadersMiddleware();

        self::assertFalse(
            $middleware->process($httpRequest, $this->handler($response))->hasHeader('Strict-Transport-Security'),
        );

        $always = new SecurityHeadersMiddleware(new SecurityHeadersOptions(
            hstsMaxAge: 600,
            hstsIncludeSubDomains: false,
            hstsPreload: true,
            hstsAlways: true,
        ));
        $result = $always->process($httpRequest, $this->handler($response));

        self::assertSame('max-age=600; preload', $result->getHeaderLine('Strict-Transport-Security'));
    }

    public function testHstsIsEnabledWhenServerParamsMarkConnectionAsHttps(): void
    {
        $response = new Response(200, [], 'ok');
        $middleware = new SecurityHeadersMiddleware();
        $httpsParamRequest = new ServerRequest(
            'GET',
            'http://example.com/dashboard',
            [],
            null,
            '1.1',
            ['REMOTE_ADDR' => '203.0.113.10', 'HTTPS' => 'on'],
        );

        $result = $middleware->process($httpsParamRequest, $this->handler($response));
        self::assertSame('max-age=31536000; includeSubDomains', $result->getHeaderLine('Strict-Transport-Security'));

        $plainRequest = new ServerRequest(
            'GET',
            'https://example.com/dashboard',
            [],
            null,
            '1.1',
            ['REMOTE_ADDR' => '203.0.113.10', 'HTTPS' => 'off'],
        );
        self::assertFalse(
            $middleware->process($plainRequest, $this->handler($response))->hasHeader('Strict-Transport-Security'),
        );
    }

    public function testHstsUsesTrustedProxyProto(): void
    {
        $httpRequest = new ServerRequest(
            'GET',
            '/dashboard',
            ['X-Forwarded-Proto' => 'https'],
            null,
            '1.1',
            ['REMOTE_ADDR' => '10.0.0.5'],
        );
        $response = new Response(200, [], 'ok');
        $trustedResolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $middleware = new SecurityHeadersMiddleware(null, $trustedResolver);

        $result = $middleware->process($httpRequest, $this->handler($response));
        self::assertSame('max-age=31536000; includeSubDomains', $result->getHeaderLine('Strict-Transport-Security'));

        $untrusted = new SecurityHeadersMiddleware(null, new ClientIpResolver());
        self::assertFalse(
            $untrusted->process($httpRequest, $this->handler($response))->hasHeader('Strict-Transport-Security'),
        );

        $spoofed = new ServerRequest(
            'GET',
            '/dashboard',
            ['X-Forwarded-Proto' => 'https'],
            null,
            '1.1',
            ['REMOTE_ADDR' => '203.0.113.10'],
        );
        self::assertFalse(
            $middleware->process($spoofed, $this->handler($response))->hasHeader('Strict-Transport-Security'),
        );
    }

    public function testOverrideExistingFalsePreservesHandlerHeaders(): void
    {
        $response = new Response(200, [
            'Content-Security-Policy' => "default-src 'none'",
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'custom',
        ], 'ok');
        $middleware = new SecurityHeadersMiddleware(new SecurityHeadersOptions(csp: CspBuilder::strict()));
        $result = $middleware->process($this->request(), $this->handler($response));

        self::assertSame("default-src 'none'", $result->getHeaderLine('Content-Security-Policy'));
        self::assertSame('SAMEORIGIN', $result->getHeaderLine('X-Frame-Options'));
        self::assertSame('custom', $result->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('same-origin', $result->getHeaderLine('Cross-Origin-Opener-Policy'));
    }

    public function testOverrideExistingTrueReplacesHandlerHeadersWithoutDuplicates(): void
    {
        $response = new Response(200, [
            'Content-Security-Policy' => "default-src 'none'",
            'X-Frame-Options' => 'SAMEORIGIN',
        ], 'ok');
        $middleware = new SecurityHeadersMiddleware(new SecurityHeadersOptions(
            csp: CspBuilder::strict(),
            overrideExisting: true,
        ));
        $result = $middleware->process($this->request(), $this->handler($response));

        self::assertCount(1, $result->getHeader('Content-Security-Policy'));
        self::assertStringContainsString("default-src 'self'", $result->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString("object-src 'none'", $result->getHeaderLine('Content-Security-Policy'));
        self::assertSame('DENY', $result->getHeaderLine('X-Frame-Options'));
    }

    public function testPermissionsPolicyAndCoepAndCustomHeaders(): void
    {
        $options = new SecurityHeadersOptions(
            permissionsPolicy: (new PermissionsPolicy())
                ->feature('camera')
                ->feature('geolocation', ['self', 'https://example.com']),
            crossOriginEmbedderPolicy: CrossOriginEmbedderPolicy::RequireCorp,
            frameOptions: FrameOption::SameOrigin,
            referrerPolicy: 'no-referrer',
            customHeaders: [
                'X-Custom' => 'value',
                'X-Multi' => ['one', 'two'],
            ],
        );
        $middleware = new SecurityHeadersMiddleware($options);
        $result = $middleware->process($this->request(), $this->handler(new Response(200, [], 'ok')));

        self::assertSame('camera=(), geolocation=(self "https://example.com")', $result->getHeaderLine('Permissions-Policy'));
        self::assertSame('require-corp', $result->getHeaderLine('Cross-Origin-Embedder-Policy'));
        self::assertSame('SAMEORIGIN', $result->getHeaderLine('X-Frame-Options'));
        self::assertSame('no-referrer', $result->getHeaderLine('Referrer-Policy'));
        self::assertSame('value', $result->getHeaderLine('X-Custom'));
        self::assertSame(['one', 'two'], $result->getHeader('X-Multi'));
    }

    public function testCustomHeadersCanOverrideBuiltInHeaders(): void
    {
        $options = new SecurityHeadersOptions(
            csp: CspBuilder::strict(),
            customHeaders: [
                'Content-Security-Policy' => "default-src 'none'",
                'X-Frame-Options' => 'SAMEORIGIN',
            ],
        );
        $result = (new SecurityHeadersMiddleware($options))->process($this->request(), $this->handler(new Response(200)));

        self::assertSame("default-src 'none'", $result->getHeaderLine('Content-Security-Policy'));
        self::assertSame('SAMEORIGIN', $result->getHeaderLine('X-Frame-Options'));
    }

    public function testNonceIsGeneratedLazilyAndSharedWithHandler(): void
    {
        $captured = null;
        $handler = $this->handler(new Response(200, [], 'ok'), static function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = [
                'nonce' => SecurityHeadersMiddleware::nonceFromRequest($request),
                'attribute' => $request->getAttribute(CspNonce::class),
                'policy' => $request->getAttribute(ContentSecurityPolicy::class),
            ];

            return new Response(200, [], 'ok');
        });
        $options = new SecurityHeadersOptions(
            csp: CspBuilder::strict(),
            cspNonceDirectives: ['script-src', 'style-src'],
        );
        $middleware = new SecurityHeadersMiddleware($options);
        $result = $middleware->process($this->request(), $handler);

        $csp = $result->getHeaderLine('Content-Security-Policy');
        self::assertIsArray($captured);
        self::assertIsString($captured['nonce']);
        self::assertNotSame('', $captured['nonce']);
        self::assertInstanceOf(CspNonce::class, $captured['attribute']);
        self::assertSame($captured['nonce'], $captured['attribute']->value);
        self::assertInstanceOf(ContentSecurityPolicy::class, $captured['policy']);
        self::assertStringContainsString("script-src 'self' 'nonce-" . $captured['nonce'] . "'", $csp);
        self::assertStringContainsString("style-src 'self' 'nonce-" . $captured['nonce'] . "'", $csp);

        $second = $middleware->process($this->request(), $this->handler(new Response(200)));
        self::assertNotSame($result->getHeaderLine('Content-Security-Policy'), $second->getHeaderLine('Content-Security-Policy'));
    }

    public function testExistingPolicyNonceIsExposedThroughRequestAttribute(): void
    {
        $nonce = CspNonce::generate()->value;
        $policy = (new ContentSecurityPolicy())
            ->directive('script-src', "'self'")
            ->withNonce($nonce, ['script-src']);
        $captured = null;
        $handler = $this->handler(new Response(200), static function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = SecurityHeadersMiddleware::nonceFromRequest($request);

            return new Response(200, [], 'ok');
        });

        $result = (new SecurityHeadersMiddleware(new SecurityHeadersOptions(csp: $policy)))
            ->process($this->request(), $handler);

        self::assertSame($nonce, $captured);
        self::assertStringContainsString("'nonce-" . $nonce . "'", $result->getHeaderLine('Content-Security-Policy'));
        self::assertNull(SecurityHeadersMiddleware::nonceFromRequest($this->request()));
    }

    public function testNoNonceAttributeWhenCspIsNotConfigured(): void
    {
        $captured = 'not-called';
        $handler = $this->handler(new Response(200), static function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = SecurityHeadersMiddleware::nonceFromRequest($request);

            return new Response(200, [], 'ok');
        });

        (new SecurityHeadersMiddleware(new SecurityHeadersOptions(cspNonceDirectives: ['script-src'])))
            ->process($this->request(), $handler);

        self::assertNull($captured);
    }

    public function testReportOnlyPolicyHeader(): void
    {
        $options = new SecurityHeadersOptions(
            csp: (new ContentSecurityPolicy())->directive('default-src', "'self'")->reportOnly(),
        );
        $result = (new SecurityHeadersMiddleware($options))->process($this->request(), $this->handler(new Response(200)));

        self::assertFalse($result->hasHeader('Content-Security-Policy'));
        self::assertSame("default-src 'self'", $result->getHeaderLine('Content-Security-Policy-Report-Only'));
    }

    public function testApiProfileCanDisableHeadersAndKeepServerHeaders(): void
    {
        $options = new SecurityHeadersOptions(
            hsts: false,
            xContentTypeOptions: false,
            frameOptions: null,
            referrerPolicy: null,
            permissionsPolicy: null,
            crossOriginOpenerPolicy: null,
            crossOriginEmbedderPolicy: null,
            crossOriginResourcePolicy: null,
            xssProtection: false,
            removeServerHeader: false,
            removePoweredBy: false,
            customHeaders: ['X-API-Version' => 'v1'],
        );
        $response = new Response(200, ['Server' => 'AppServer', 'X-Powered-By' => 'App'], '{}');
        $result = (new SecurityHeadersMiddleware($options))->process($this->request(), $this->handler($response));

        self::assertSame('v1', $result->getHeaderLine('X-API-Version'));
        self::assertSame('AppServer', $result->getHeaderLine('Server'));
        self::assertSame('App', $result->getHeaderLine('X-Powered-By'));

        foreach ([
            'Strict-Transport-Security',
            'X-Content-Type-Options',
            'X-Frame-Options',
            'Referrer-Policy',
            'Permissions-Policy',
            'Cross-Origin-Opener-Policy',
            'Cross-Origin-Embedder-Policy',
            'Cross-Origin-Resource-Policy',
            'X-XSS-Protection',
            'Content-Security-Policy',
        ] as $header) {
            self::assertFalse($result->hasHeader($header), 'Unexpected header ' . $header);
        }
    }
}
