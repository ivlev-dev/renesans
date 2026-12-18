<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Csrf\CsrfOptions;
use Renesans\Csrf\CsrfTokenManager;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionOptions;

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

$sessionOptions = new SessionOptions(secure: false, gcProbability: 0);
$sessionManager = new SessionManager(new InMemorySessionStore(), $sessionOptions);
$session = $sessionManager->start(new ServerRequest('GET', 'https://example.com/'));
$token = $session->csrfToken();

$handler = new class () implements RequestHandlerInterface {
    public ?ServerRequestInterface $request = null;

    private ResponseInterface $response;

    public function __construct()
    {
        $this->response = new Response(200, [], 'ok');
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->request = $request;

        return $this->response;
    }
};

$middleware = new CsrfMiddleware();
$sessionMiddleware = new Renesans\Session\SessionMiddleware($sessionManager);

$safeGet = (new ServerRequest('GET', 'https://example.com/form'))->withAttribute(Session::class, $session);
$validHeader = (new ServerRequest('POST', 'https://example.com/submit', ['X-CSRF-Token' => $token]))
    ->withAttribute(Session::class, $session);
$validFormParsed = (new ServerRequest('POST', 'https://example.com/submit', [
    'Content-Type' => 'application/x-www-form-urlencoded',
]))->withParsedBody(['_token' => $token, 'name' => 'Alice'])->withAttribute(Session::class, $session);
$validFormRaw = (new ServerRequest(
    'POST',
    'https://example.com/submit',
    ['Content-Type' => 'application/x-www-form-urlencoded'],
    http_build_query(['_token' => $token, 'name' => 'Alice']),
))->withAttribute(Session::class, $session);
$invalidPost = (new ServerRequest('POST', 'https://example.com/submit', ['X-CSRF-Token' => 'wrong']))
    ->withAttribute(Session::class, $session);
$missingPost = (new ServerRequest('POST', 'https://example.com/submit'))
    ->withAttribute(Session::class, $session);

$runBench('csrf_safe_get_pass_attribute', 'csrf', 'CsrfMiddleware safe GET passes through and attaches CsrfToken attribute', static function () use ($middleware, $safeGet, $handler): void {
    $middleware->process($safeGet, $handler);
});

$runBench('csrf_post_valid_header', 'csrf', 'CsrfMiddleware POST with valid X-CSRF-Token header', static function () use ($middleware, $validHeader, $handler): void {
    $middleware->process($validHeader, $handler);
});

$runBench('csrf_post_valid_form_parsed', 'csrf', 'CsrfMiddleware POST with valid parsed body form field', static function () use ($middleware, $validFormParsed, $handler): void {
    $middleware->process($validFormParsed, $handler);
});

$runBench('csrf_post_valid_form_raw', 'csrf', 'CsrfMiddleware POST with valid raw urlencoded body', static function () use ($middleware, $validFormRaw, $handler): void {
    $middleware->process($validFormRaw, $handler);
});

$runBench('csrf_post_invalid_403', 'csrf', 'CsrfMiddleware POST with invalid token returns 403', static function () use ($middleware, $invalidPost, $handler): void {
    $middleware->process($invalidPost, $handler);
});

$runBench('csrf_post_missing_403', 'csrf', 'CsrfMiddleware POST without token returns 403', static function () use ($middleware, $missingPost, $handler): void {
    $middleware->process($missingPost, $handler);
});

$exceptMiddleware = new CsrfMiddleware(new CsrfOptions(exceptPaths: ['/webhook', '/api/*', '/hooks/*/events']));
$exceptRequest = (new ServerRequest('POST', 'https://example.com/api/orders'))->withAttribute(Session::class, $session);
$runBench('csrf_except_paths_skip', 'csrf', 'CsrfMiddleware exceptPaths glob skip on POST', static function () use ($exceptMiddleware, $exceptRequest, $handler): void {
    $exceptMiddleware->process($exceptRequest, $handler);
});

$skipWhenMiddleware = new CsrfMiddleware(new CsrfOptions(
    skipWhen: static fn (ServerRequestInterface $request): bool => $request->getHeaderLine('X-Internal') === '1',
));
$skipWhenRequest = (new ServerRequest('DELETE', 'https://example.com/resource', ['X-Internal' => '1']))
    ->withAttribute(Session::class, $session);
$runBench('csrf_skip_when', 'csrf', 'CsrfMiddleware skipWhen callback returns true', static function () use ($skipWhenMiddleware, $skipWhenRequest, $handler): void {
    $skipWhenMiddleware->process($skipWhenRequest, $handler);
});

$manager = new CsrfTokenManager();
$managerRequest = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(Session::class, $session);
$runBench('csrf_token_manager_token', 'csrf', 'CsrfTokenManager::token resolves session token', static function () use ($manager, $managerRequest): void {
    $manager->token($managerRequest);
});

$runBench('csrf_token_manager_verify', 'csrf', 'CsrfTokenManager::verify constant-time token check', static function () use ($manager, $managerRequest, $token): void {
    $manager->verify($managerRequest, $token);
});

$runBench('csrf_hidden_input', 'csrf', 'CsrfMiddleware::hiddenInput escaped hidden field from Session', static function () use ($session): void {
    CsrfMiddleware::hiddenInput($session);
});

$stackHandler = new class ($middleware, $handler) implements RequestHandlerInterface {
    public function __construct(
        private readonly CsrfMiddleware $csrf,
        private readonly RequestHandlerInterface $inner,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->csrf->process($request, $this->inner);
    }
};
$stackRequest = new ServerRequest('GET', 'https://example.com/form');

$runBench('csrf_safe_get_session_middleware', 'csrf', 'SessionMiddleware + CsrfMiddleware safe GET', static function () use ($sessionMiddleware, $stackHandler, $stackRequest): void {
    $sessionMiddleware->process($stackRequest, $stackHandler);
});
