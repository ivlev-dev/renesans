<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\RateLimit\ClientIpRateLimitKeyResolver;
use Renesans\Security\ClientIpResolver;
use Renesans\Security\ContentSecurityPolicy;
use Renesans\Security\CspBuilder;
use Renesans\Security\ForwardedHeader;
use Renesans\Security\PermissionsPolicy;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\SecurityHeadersOptions;
use Renesans\Security\TrustedProxies;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$handlerResponse = new Response(
    200,
    [
        'Content-Type' => 'text/html; charset=utf-8',
        'Set-Cookie' => ['session=abc; Path=/; HttpOnly', 'theme=dark; Path=/'],
        'Server' => 'BenchServer',
        'X-Powered-By' => 'PHP',
    ],
    '<html><body>ok</body></html>',
);

$handler = new class ($handlerResponse) implements RequestHandlerInterface {
    public function __construct(private readonly ResponseInterface $response)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->response;
    }
};

$httpsRequest = new ServerRequest(
    'GET',
    new Uri('https://example.com/dashboard'),
    ['Accept' => 'text/html'],
    null,
    '1.1',
    ['REMOTE_ADDR' => '203.0.113.10'],
);

$strictMiddleware = new SecurityHeadersMiddleware(new SecurityHeadersOptions(
    csp: CspBuilder::strict(),
    permissionsPolicy: (new PermissionsPolicy())
        ->feature('camera')
        ->feature('geolocation', ['self', 'https://example.com'])
        ->feature('microphone', '()')
        ->feature('fullscreen', '*'),
    hstsMaxAge: 63072000,
    hstsPreload: true,
));

$defaultMiddleware = new SecurityHeadersMiddleware(new SecurityHeadersOptions(
    csp: CspBuilder::strict(),
    cspNonceDirectives: ['script-src', 'style-src'],
));

$trustedMiddleware = new SecurityHeadersMiddleware(
    new SecurityHeadersOptions(
        hstsMaxAge: 31536000,
        hstsIncludeSubDomains: true,
        hstsPreload: true,
        permissionsPolicy: (new PermissionsPolicy())
            ->feature('camera')
            ->feature('geolocation', ['self', 'https://example.com']),
    ),
    new ClientIpResolver(new TrustedProxies(['10.0.0.0/8', '2001:db8::/32'])),
);

$proxyRequest = new ServerRequest(
    'GET',
    new Uri('/dashboard'),
    [
        'Host' => 'example.com',
        'Forwarded' => 'for=203.0.113.20;proto=https;host="public.example:8443"',
        'X-Forwarded-Proto' => 'https',
    ],
    null,
    '1.1',
    ['REMOTE_ADDR' => '10.1.2.3'],
);

$runBench('security_middleware_default', 'security', 'PSR-15 middleware without CSP on HTTPS request', static function () use ($httpsRequest, $handler): void {
    static $middleware = null;
    $middleware ??= new SecurityHeadersMiddleware();
    $middleware->process($httpsRequest, $handler);
});

$runBench('security_middleware_strict_csp_nonce', 'security', 'PSR-15 middleware with strict CSP and generated nonce', static function () use ($httpsRequest, $handler, $defaultMiddleware): void {
    $defaultMiddleware->process($httpsRequest, $handler);
});

$runBench('security_middleware_permissions_hsts_proxy', 'security', 'PSR-15 middleware with Permissions-Policy, HSTS and trusted proxy scheme', static function () use ($httpsRequest, $proxyRequest, $handler, $strictMiddleware, $trustedMiddleware): void {
    $trustedMiddleware->process($proxyRequest, $handler);
    $strictMiddleware->process($httpsRequest, $handler);
});

$runBench('security_csp_build_to_string', 'security', 'ContentSecurityPolicy immutable build and header serialization', static function (): void {
    $policy = (new ContentSecurityPolicy())
        ->directive('default-src', "'self'")
        ->directive('script-src', ["'self'", "'strict-dynamic'", 'https://cdn.example.com'])
        ->directive('style-src', "'self'")
        ->directive('img-src', ['self', 'data:', 'https:'])
        ->directive('upgrade-insecure-requests');
    $policy->toString();
});

$cspHeader = "default-src 'self'; script-src 'self' 'strict-dynamic' https://cdn.example.com; style-src 'self'; img-src 'self' data: https:; upgrade-insecure-requests";

$runBench('security_csp_from_string', 'security', 'ContentSecurityPolicy::fromString parse policy header', static function () use ($cspHeader): void {
    ContentSecurityPolicy::fromString($cspHeader);
});

$runBench('security_permissions_policy_build', 'security', 'PermissionsPolicy immutable feature build and serialization', static function (): void {
    $policy = (new PermissionsPolicy())
        ->feature('camera')
        ->feature('geolocation', ['self', 'https://example.com'])
        ->feature('microphone', '()')
        ->feature('fullscreen', '*');
    $policy->toString();
});

$permissionsHeader = 'camera=(), geolocation=(self "https://example.com"), microphone=(), fullscreen=*';

$runBench('security_permissions_policy_from_string', 'security', 'PermissionsPolicy::fromString parse policy header', static function () use ($permissionsHeader): void {
    PermissionsPolicy::fromString($permissionsHeader);
});

$trustedProxies = new TrustedProxies(['10.0.0.0/8', '192.168.0.0/16', '2001:db8::/32', '::1', '192.0.2.5'], ['10.0.0.99']);

$runBench('security_trusted_proxies_is_trusted', 'security', 'TrustedProxies::isTrusted IPv4, IPv6, CIDR and exclusion checks', static function () use ($trustedProxies): void {
    $trustedProxies->isTrusted('10.1.2.3');
    $trustedProxies->isTrusted('192.0.2.5');
    $trustedProxies->isTrusted('::ffff:192.168.4.5');
    $trustedProxies->isTrusted('2001:db8:ffff::1');
    $trustedProxies->isTrusted('203.0.113.1');
});

$forwardedHeader = 'for=192.0.2.60;proto=https;host=example.com;by=203.0.113.43, for="[2001:db8:cafe::17]:4711";proto=https;host="example.org:8443"';

$runBench('security_forwarded_parse', 'security', 'ForwardedHeader::parse two elements with IPv4, IPv6 and quoted values', static function () use ($forwardedHeader): void {
    ForwardedHeader::parse($forwardedHeader);
});

$runBench('security_forwarded_try_parse', 'security', 'ForwardedHeader::tryParse valid and malformed headers', static function () use ($forwardedHeader): void {
    ForwardedHeader::tryParse($forwardedHeader);
    ForwardedHeader::tryParse('for=bad;proto=;host="');
});

$untrustedRequest = new ServerRequest(
    'GET',
    new Uri('https://example.com/dashboard'),
    ['Host' => 'example.com'],
    null,
    '1.1',
    ['REMOTE_ADDR' => '203.0.113.10'],
);

$trustedRequest = new ServerRequest(
    'GET',
    new Uri('/dashboard'),
    [
        'Host' => 'internal.example',
        'Forwarded' => 'for=203.0.113.20;proto=https;host="public.example:8443"',
        'X-Forwarded-For' => '198.51.100.1, 10.0.0.4',
    ],
    null,
    '1.1',
    ['REMOTE_ADDR' => '10.0.0.2'],
);

$longChain = implode(', ', array_map(static fn (int $i): string => '10.0.0.' . ($i % 250 + 1), range(1, 20))) . ', 203.0.113.77';
$longXffRequest = new ServerRequest(
    'GET',
    new Uri('/dashboard'),
    ['X-Forwarded-For' => $longChain],
    null,
    '1.1',
    ['REMOTE_ADDR' => '10.0.0.2'],
);

$resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8', '2001:db8::/32']));
$untrustedResolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));

$runBench('security_client_ip_untrusted', 'security', 'ClientIpResolver::clientIp untrusted remote ignores forwarded headers', static function () use ($untrustedResolver, $untrustedRequest): void {
    $untrustedResolver->clientIp($untrustedRequest);
});

$runBench('security_client_ip_trusted', 'security', 'ClientIpResolver::clientIp trusted proxy with Forwarded header', static function () use ($resolver, $trustedRequest): void {
    $resolver->clientIp($trustedRequest);
});

$runBench('security_client_ip_long_xff', 'security', 'ClientIpResolver::clientIp long X-Forwarded-For chain with 21 hops', static function () use ($resolver, $longXffRequest): void {
    $resolver->clientIp($longXffRequest);
});

$runBench('security_client_scheme_host_port', 'security', 'ClientIpResolver scheme, host and port through trusted proxy', static function () use ($resolver, $trustedRequest): void {
    $resolver->scheme($trustedRequest);
    $resolver->host($trustedRequest);
    $resolver->port($trustedRequest);
});

$keyResolver = new ClientIpRateLimitKeyResolver($resolver);

$runBench('security_client_ip_rate_limit_key', 'security', 'ClientIpRateLimitKeyResolver::resolve trusted proxy request', static function () use ($keyResolver, $trustedRequest): void {
    $keyResolver->resolve($trustedRequest);
});
