<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\RateLimit\ClientIpRateLimitKeyResolver;
use Renesans\Security\ClientIpResolver;
use Renesans\Security\ContentSecurityPolicy;
use Renesans\Security\CrossOriginEmbedderPolicy;
use Renesans\Security\CrossOriginOpenerPolicy;
use Renesans\Security\CrossOriginResourcePolicy;
use Renesans\Security\CspBuilder;
use Renesans\Security\FrameOption;
use Renesans\Security\InvalidProxyException;
use Renesans\Security\PermissionsPolicy;
use Renesans\Security\ReferrerPolicy;
use Renesans\Security\SecurityException;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\SecurityHeadersOptions;
use Renesans\Bindings\Security\SecurityServiceProvider;
use Renesans\Security\TrustedProxies;
use Renesans\Security\XssProtection;
use Throwable;

final class SecurityServiceProviderTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @rmdir($path);
        }

        $this->paths = [];
        parent::tearDown();
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-security-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config): Application
    {
        return new Application($this->tempDirectory(), new Config($config), new Env());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function bootedApp(array $config): Application
    {
        $app = $this->app($config);
        $app->register(new SecurityServiceProvider());
        $app->boot();

        return $app;
    }

    private static function handler(?ResponseInterface $response = null, ?\Closure $onHandle = null): RequestHandlerInterface
    {
        $response ??= new Response(200, [], 'ok');

        return new class ($response, $onHandle) implements RequestHandlerInterface {
            public function __construct(
                private readonly ResponseInterface $response,
                private readonly ?\Closure $onHandle,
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
    public function itRegistersDefaultServicesFromEmptyConfig(): void
    {
        $app = $this->bootedApp([]);
        $trustedProxies = $app->get(TrustedProxies::class);
        $resolver = $app->get(ClientIpResolver::class);
        $options = $app->get(SecurityHeadersOptions::class);
        $middleware = $app->get(SecurityHeadersMiddleware::class);
        $keyResolver = $app->get(ClientIpRateLimitKeyResolver::class);

        self::assertInstanceOf(TrustedProxies::class, $trustedProxies);
        self::assertTrue($trustedProxies->isEmpty());
        self::assertSame($trustedProxies, $app->get(TrustedProxies::class));
        self::assertInstanceOf(ClientIpResolver::class, $resolver);
        self::assertSame($resolver, $app->get(ClientIpResolver::class));
        self::assertSame($trustedProxies, $resolver->trustedProxies());
        self::assertInstanceOf(SecurityHeadersOptions::class, $options);
        self::assertSame($options, $app->get(SecurityHeadersOptions::class));
        self::assertNull($options->csp);
        self::assertTrue($options->hsts);
        self::assertSame(FrameOption::Deny, $options->frameOptions);
        self::assertInstanceOf(SecurityHeadersMiddleware::class, $middleware);
        self::assertSame($middleware, $app->get(SecurityHeadersMiddleware::class));
        self::assertInstanceOf(ClientIpRateLimitKeyResolver::class, $keyResolver);
        self::assertSame($keyResolver, $app->get(ClientIpRateLimitKeyResolver::class));
        self::assertSame(
            '203.0.113.5',
            $keyResolver->resolve(new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '203.0.113.5'])),
        );

        $handlerResponse = new Response(200, [
            'Server' => 'nginx',
            'X-Powered-By' => 'PHP',
            'X-Frame-Options' => 'SAMEORIGIN',
        ], 'ok');
        $response = $middleware->process(
            new ServerRequest('GET', 'https://example.com/'),
            self::handler($handlerResponse),
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Server'));
        self::assertFalse($response->hasHeader('X-Powered-By'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame('0', $response->getHeaderLine('X-XSS-Protection'));
        self::assertSame('same-origin', $response->getHeaderLine('Cross-Origin-Opener-Policy'));
        self::assertSame('same-origin', $response->getHeaderLine('Cross-Origin-Resource-Policy'));
        self::assertStringStartsWith('max-age=31536000', $response->getHeaderLine('Strict-Transport-Security'));

        $app->shutdown();
    }

    #[Test]
    public function itBuildsOptionsFromConfigAndAppliesThem(): void
    {
        $csp = CspBuilder::strict();
        $permissions = (new PermissionsPolicy())->feature('camera')->feature('geolocation', ['self']);
        $customHeaders = ['X-Custom' => ['one', 'two'], 'X-Single' => 'value'];
        $app = $this->bootedApp([
            'security' => [
                'csp' => $csp,
                'hsts' => true,
                'hsts_max_age' => 12345,
                'hsts_include_subdomains' => false,
                'hsts_preload' => true,
                'hsts_always' => true,
                'x_content_type_options' => false,
                'frame_options' => 'SAMEORIGIN',
                'referrer_policy' => 'no-referrer',
                'permissions_policy' => $permissions,
                'cross_origin_opener_policy' => 'same-origin-allow-popups',
                'cross_origin_embedder_policy' => 'require-corp',
                'cross_origin_resource_policy' => 'cross-origin',
                'xss_protection' => '1; mode=block',
                'remove_server_header' => false,
                'remove_powered_by' => false,
                'custom_headers' => $customHeaders,
                'csp_nonce_directives' => ['script-src', 'style-src'],
                'override_existing' => true,
            ],
        ]);

        $options = $app->get(SecurityHeadersOptions::class);
        self::assertInstanceOf(SecurityHeadersOptions::class, $options);
        self::assertSame($csp, $options->csp);
        self::assertTrue($options->hsts);
        self::assertSame(12345, $options->hstsMaxAge);
        self::assertFalse($options->hstsIncludeSubDomains);
        self::assertTrue($options->hstsPreload);
        self::assertTrue($options->hstsAlways);
        self::assertFalse($options->xContentTypeOptions);
        self::assertSame('SAMEORIGIN', $options->frameOptions);
        self::assertSame('no-referrer', $options->referrerPolicy);
        self::assertSame($permissions, $options->permissionsPolicy);
        self::assertSame('same-origin-allow-popups', $options->crossOriginOpenerPolicy);
        self::assertSame('require-corp', $options->crossOriginEmbedderPolicy);
        self::assertSame('cross-origin', $options->crossOriginResourcePolicy);
        self::assertSame('1; mode=block', $options->xssProtection);
        self::assertFalse($options->removeServerHeader);
        self::assertFalse($options->removePoweredBy);
        self::assertSame($customHeaders, $options->customHeaders);
        self::assertSame(['script-src', 'style-src'], $options->cspNonceDirectives);
        self::assertTrue($options->overrideExisting);

        $middleware = $app->get(SecurityHeadersMiddleware::class);
        $capturedRequest = null;
        $response = $middleware->process(
            new ServerRequest('GET', 'http://example.com/'),
            self::handler(
                new Response(200, ['Server' => 'nginx', 'X-Powered-By' => 'PHP', 'X-Frame-Options' => 'SAMEORIGIN'], 'ok'),
                static function (ServerRequestInterface $request) use (&$capturedRequest): void {
                    $capturedRequest = $request;
                },
            ),
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('nginx', $response->getHeaderLine('Server'));
        self::assertSame('PHP', $response->getHeaderLine('X-Powered-By'));
        self::assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'));
        self::assertFalse($response->hasHeader('X-Content-Type-Options'));
        self::assertStringContainsString('max-age=12345; preload', $response->getHeaderLine('Strict-Transport-Security'));
        self::assertSame('1; mode=block', $response->getHeaderLine('X-XSS-Protection'));
        self::assertSame('require-corp', $response->getHeaderLine('Cross-Origin-Embedder-Policy'));
        self::assertSame('cross-origin', $response->getHeaderLine('Cross-Origin-Resource-Policy'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        self::assertSame('one, two', $response->getHeaderLine('X-Custom'));
        self::assertSame(['one', 'two'], $response->getHeader('X-Custom'));
        self::assertSame('value', $response->getHeaderLine('X-Single'));
        self::assertStringContainsString('nonce-', $response->getHeaderLine('Content-Security-Policy'));
        self::assertNotNull($capturedRequest);
        $nonce = SecurityHeadersMiddleware::nonceFromRequest($capturedRequest);
        self::assertNotNull($nonce);
        self::assertStringContainsString("'nonce-" . $nonce . "'", $response->getHeaderLine('Content-Security-Policy'));

        $app->shutdown();
    }

    #[Test]
    public function itSupportsCspAndPolicyVariants(): void
    {
        $defaultCspApp = $this->bootedApp(['security' => ['csp' => 'default']]);
        $defaultOptions = $defaultCspApp->get(SecurityHeadersOptions::class);
        self::assertInstanceOf(SecurityHeadersOptions::class, $defaultOptions);
        self::assertInstanceOf(ContentSecurityPolicy::class, $defaultOptions->csp);
        self::assertStringContainsString("style-src 'self' 'unsafe-inline'", $defaultOptions->csp->toString());
        $defaultCspApp->shutdown();

        $arrayCspApp = $this->bootedApp([
            'security' => [
                'csp' => [
                    'default-src' => "'self'",
                    'script-src' => ["'self'", 'https://cdn.example.com'],
                    'upgrade-insecure-requests' => true,
                    'object-src' => false,
                ],
                'permissions_policy' => [
                    'camera' => '',
                    'geolocation' => ['self'],
                    'fullscreen' => '*',
                ],
            ],
        ]);
        $arrayOptions = $arrayCspApp->get(SecurityHeadersOptions::class);
        self::assertInstanceOf(SecurityHeadersOptions::class, $arrayOptions);
        self::assertInstanceOf(ContentSecurityPolicy::class, $arrayOptions->csp);
        $cspString = $arrayOptions->csp->toString();
        self::assertStringContainsString("default-src 'self'", $cspString);
        self::assertStringContainsString('upgrade-insecure-requests', $cspString);
        self::assertStringNotContainsString('object-src', $cspString);
        self::assertInstanceOf(PermissionsPolicy::class, $arrayOptions->permissionsPolicy);
        $policyString = $arrayOptions->permissionsPolicy->toString();
        self::assertStringContainsString('camera=()', $policyString);
        self::assertStringContainsString('fullscreen=*', $policyString);
        $arrayCspApp->shutdown();

        $nullCspApp = $this->bootedApp(['security' => ['csp' => false, 'permissions_policy' => false]]);
        $nullOptions = $nullCspApp->get(SecurityHeadersOptions::class);
        self::assertInstanceOf(SecurityHeadersOptions::class, $nullOptions);
        self::assertNull($nullOptions->csp);
        self::assertNull($nullOptions->permissionsPolicy);
        $nullCspApp->shutdown();

        $headerCspApp = $this->bootedApp([
            'security' => [
                'csp' => "default-src 'self'; script-src 'self'",
                'permissions_policy' => 'camera=(), geolocation=(self)',
                'frame_options' => FrameOption::SameOrigin,
                'referrer_policy' => ReferrerPolicy::NoReferrer,
                'cross_origin_opener_policy' => CrossOriginOpenerPolicy::UnsafeNone,
                'cross_origin_embedder_policy' => CrossOriginEmbedderPolicy::Credentialless,
                'cross_origin_resource_policy' => CrossOriginResourcePolicy::CrossOrigin,
                'xss_protection' => XssProtection::Enabled,
            ],
        ]);
        $headerOptions = $headerCspApp->get(SecurityHeadersOptions::class);
        self::assertInstanceOf(SecurityHeadersOptions::class, $headerOptions);
        self::assertIsString($headerOptions->csp);
        self::assertIsString($headerOptions->permissionsPolicy);
        self::assertSame(FrameOption::SameOrigin, $headerOptions->frameOptions);
        self::assertSame(ReferrerPolicy::NoReferrer, $headerOptions->referrerPolicy);
        self::assertSame(CrossOriginOpenerPolicy::UnsafeNone, $headerOptions->crossOriginOpenerPolicy);
        self::assertSame(CrossOriginEmbedderPolicy::Credentialless, $headerOptions->crossOriginEmbedderPolicy);
        self::assertSame(CrossOriginResourcePolicy::CrossOrigin, $headerOptions->crossOriginResourcePolicy);
        self::assertSame(XssProtection::Enabled, $headerOptions->xssProtection);
        $headerCspApp->shutdown();

        $explicitTrueApp = $this->bootedApp(['security' => ['csp' => true]]);
        $explicitTrueOptions = $explicitTrueApp->get(SecurityHeadersOptions::class);
        self::assertInstanceOf(SecurityHeadersOptions::class, $explicitTrueOptions);
        self::assertInstanceOf(ContentSecurityPolicy::class, $explicitTrueOptions->csp);
        $explicitTrueApp->shutdown();
    }

    #[Test]
    public function itBuildsTrustedProxiesAndResolverFromConfigAndLegacyFallback(): void
    {
        $app = $this->bootedApp([
            'security' => [
                'trusted_proxies' => ['10.0.0.0/8', '::1'],
                'excluded_proxies' => ['10.10.0.0/16'],
            ],
        ]);
        $trusted = $app->get(TrustedProxies::class);
        $resolver = $app->get(ClientIpResolver::class);
        self::assertInstanceOf(TrustedProxies::class, $trusted);
        self::assertTrue($trusted->isTrusted('10.0.0.5'));
        self::assertFalse($trusted->isTrusted('10.10.1.2'));
        self::assertTrue($trusted->isTrusted('::1'));

        $request = new ServerRequest(
            'GET',
            '/',
            ['X-Forwarded-For' => '203.0.113.9'],
            null,
            '1.1',
            ['REMOTE_ADDR' => '10.0.0.5'],
        );
        self::assertSame('203.0.113.9', $resolver->clientIp($request));
        $app->shutdown();

        $legacyApp = $this->bootedApp([
            'auth' => [
                'rate_limits' => [
                    'trusted_proxies' => ['10.0.0.0/8'],
                ],
            ],
        ]);
        $legacyProxies = $legacyApp->get(TrustedProxies::class);
        self::assertInstanceOf(TrustedProxies::class, $legacyProxies);
        self::assertTrue($legacyProxies->isTrusted('10.0.0.7'));
        $legacyApp->shutdown();

        $rateLimitLegacyApp = $this->bootedApp([
            'rate_limit' => [
                'trusted_proxies' => ['192.0.2.0/24'],
            ],
        ]);
        $rateLimitLegacyProxies = $rateLimitLegacyApp->get(TrustedProxies::class);
        self::assertInstanceOf(TrustedProxies::class, $rateLimitLegacyProxies);
        self::assertTrue($rateLimitLegacyProxies->isTrusted('192.0.2.15'));
        $rateLimitLegacyApp->shutdown();
    }

    #[Test]
    public function itUsesExplicitConfigObjectsAndRespectsContainerOverrides(): void
    {
        $trusted = new TrustedProxies(['10.0.0.0/8']);
        $resolver = new ClientIpResolver($trusted);
        $options = new SecurityHeadersOptions(csp: CspBuilder::strict());
        $middleware = new SecurityHeadersMiddleware($options, $resolver);
        $keyResolver = new ClientIpRateLimitKeyResolver($resolver);

        $app = $this->bootedApp([
            'security' => [
                'trusted_proxies' => $trusted,
                'client_ip_resolver' => $resolver,
                'options' => $options,
                'middleware' => $middleware,
                'rate_limit_key_resolver' => $keyResolver,
            ],
        ]);

        self::assertSame($trusted, $app->get(TrustedProxies::class));
        self::assertSame($resolver, $app->get(ClientIpResolver::class));
        self::assertSame($options, $app->get(SecurityHeadersOptions::class));
        self::assertSame($middleware, $app->get(SecurityHeadersMiddleware::class));
        self::assertSame($keyResolver, $app->get(ClientIpRateLimitKeyResolver::class));
        $app->shutdown();

        $overrideApp = $this->app([
            'security' => [
                'options' => 'invalid-but-ignored',
                'trusted_proxies' => 'invalid-but-ignored',
            ],
        ]);
        $overrideTrusted = new TrustedProxies(['192.0.2.0/24']);
        $overrideResolver = new ClientIpResolver($overrideTrusted);
        $overrideOptions = new SecurityHeadersOptions(hsts: false);
        $overrideMiddleware = new SecurityHeadersMiddleware($overrideOptions, $overrideResolver);
        $overrideKeyResolver = new ClientIpRateLimitKeyResolver($overrideResolver);
        $container = $overrideApp->getContainer();
        $container->value(TrustedProxies::class, $overrideTrusted);
        $container->value(ClientIpResolver::class, $overrideResolver);
        $container->value(SecurityHeadersOptions::class, $overrideOptions);
        $container->value(SecurityHeadersMiddleware::class, $overrideMiddleware);
        $container->value(ClientIpRateLimitKeyResolver::class, $overrideKeyResolver);
        $overrideApp->register(new SecurityServiceProvider());
        $overrideApp->boot();

        self::assertSame($overrideTrusted, $overrideApp->get(TrustedProxies::class));
        self::assertSame($overrideResolver, $overrideApp->get(ClientIpResolver::class));
        self::assertSame($overrideOptions, $overrideApp->get(SecurityHeadersOptions::class));
        self::assertSame($overrideMiddleware, $overrideApp->get(SecurityHeadersMiddleware::class));
        self::assertSame($overrideKeyResolver, $overrideApp->get(ClientIpRateLimitKeyResolver::class));
        $overrideApp->shutdown();
    }

    #[Test]
    public function itIsLazyForProxyAndOptionsValidationDuringBoot(): void
    {
        $proxyApp = $this->app([
            'security' => [
                'trusted_proxies' => ['not-an-ip'],
            ],
        ]);
        $proxyApp->register(new SecurityServiceProvider());
        $proxyApp->boot();

        try {
            $proxyApp->get(TrustedProxies::class);
            self::fail('Expected InvalidProxyException');
        } catch (InvalidProxyException) {
            self::addToAssertionCount(1);
        } finally {
            $proxyApp->shutdown();
        }

        $optionsApp = $this->app([
            'security' => [
                'frame_options' => 'BAD',
            ],
        ]);
        $optionsApp->register(new SecurityServiceProvider());
        $optionsApp->boot();

        try {
            $optionsApp->get(SecurityHeadersOptions::class);
            self::fail('Expected SecurityException');
        } catch (SecurityException) {
            self::addToAssertionCount(1);
        } finally {
            $optionsApp->shutdown();
        }
    }

    #[Test]
    public function itRejectsInvalidConfiguration(): void
    {
        $invalidConfigs = [
            ['security' => 'invalid'],
            ['security' => ['options' => 'bad']],
            ['security' => ['middleware' => 'bad']],
            ['security' => ['client_ip_resolver' => 'bad']],
            ['security' => ['rate_limit_key_resolver' => 'bad']],
            ['security' => ['trusted_proxies' => 'not-array']],
            ['security' => ['trusted_proxies' => ['not-an-ip']]],
            ['security' => ['excluded_proxies' => 'not-array']],
            ['security' => ['excluded_proxies' => ['not-an-ip']]],
            ['security' => ['csp' => 123]],
            ['security' => ['csp' => '']],
            ['security' => ['csp' => ['default-src' => 123]]],
            ['security' => ['csp' => ['default-src' => [123]]]],
            ['security' => ['csp' => ['bad directive' => ["'self'"]]]],
            ['security' => ['csp' => "default-src 'self'\n"]],
            ['security' => ['hsts' => 'yes']],
            ['security' => ['hsts_max_age' => 'abc']],
            ['security' => ['hsts_max_age' => -1]],
            ['security' => ['hsts_include_subdomains' => 'yes']],
            ['security' => ['hsts_preload' => 'yes']],
            ['security' => ['hsts_always' => 'yes']],
            ['security' => ['x_content_type_options' => 'yes']],
            ['security' => ['frame_options' => 'BAD']],
            ['security' => ['frame_options' => true]],
            ['security' => ['referrer_policy' => 'bad-value']],
            ['security' => ['referrer_policy' => 123]],
            ['security' => ['permissions_policy' => '']],
            ['security' => ['permissions_policy' => 'bad header']],
            ['security' => ['permissions_policy' => ['camera' => 123]]],
            ['security' => ['permissions_policy' => ['camera' => [123]]]],
            ['security' => ['permissions_policy' => [123 => 'self']]],
            ['security' => ['cross_origin_opener_policy' => 'bad']],
            ['security' => ['cross_origin_embedder_policy' => 'bad']],
            ['security' => ['cross_origin_resource_policy' => 'bad']],
            ['security' => ['xss_protection' => true]],
            ['security' => ['xss_protection' => 'bad']],
            ['security' => ['remove_server_header' => 'yes']],
            ['security' => ['remove_powered_by' => 'yes']],
            ['security' => ['custom_headers' => 'not-array']],
            ['security' => ['custom_headers' => [123 => 'value']]],
            ['security' => ['custom_headers' => ['X-Test' => 123]]],
            ['security' => ['custom_headers' => ['X-Test' => [123]]]],
            ['security' => ['custom_headers' => ['Bad Header' => 'value']]],
            ['security' => ['custom_headers' => ['X-Test' => "line\r\n"]]],
            ['security' => ['csp_nonce_directives' => 'script-src']],
            ['security' => ['csp_nonce_directives' => [123]]],
            ['security' => ['csp_nonce_directives' => ['bad directive']]],
            ['security' => ['override_existing' => 'yes']],
        ];

        foreach ($invalidConfigs as $index => $config) {
            $app = $this->app($config);
            $app->register(new SecurityServiceProvider());

            try {
                $app->boot();
                $app->get(SecurityHeadersMiddleware::class);
                self::fail('Expected SecurityException for invalid configuration #' . $index);
            } catch (SecurityException) {
                self::addToAssertionCount(1);
            } finally {
                if (!$app->isShutdown()) {
                    try {
                        $app->shutdown();
                    } catch (Throwable) {
                    }
                }
            }
        }
    }
}
