<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\AuthMiddleware;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Testing\AuthTestKit;
use Renesans\Testing\PhpUnit\FakeHttpClient;
use Renesans\Testing\PhpUnit\FakeMailer;
use Renesans\Testing\PhpUnit\ResponseAssertions;
use Renesans\Testing\TestClient;
use Renesans\Testing\TestClock;
use Renesans\Testing\TestResponse;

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

$router = new Router();
$router->get('/health', static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'));
$router->get('/users/{id}', static fn (ServerRequestInterface $request): ResponseInterface => new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"id":"' . $request->getAttribute('id') . '","name":"Alice","roles":["admin","user"]}',
));
$router->post('/echo', static function (ServerRequestInterface $request): ResponseInterface {
    $parsed = $request->getParsedBody();

    return new Response(
        200,
        ['Content-Type' => 'application/json'],
        json_encode(['received' => is_array($parsed) ? $parsed : [], 'method' => $request->getMethod()]) ?: '{}',
    );
});
$router->post('/json', static fn (): ResponseInterface => new Response(
    201,
    ['Content-Type' => 'application/json'],
    '{"ok":true,"data":{"id":42,"items":[{"name":"Widget"},{"name":"Gadget"}]}}',
));
$router->get('/items', static fn (): ResponseInterface => new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"items":[{"id":1},{"id":2},{"id":3}],"total":3}',
));
$router->get('/csrf', static fn (): ResponseInterface => new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"token":"csrf-token-1234567890"}',
));

$client = TestClient::fromRouter($router, baseUri: 'http://localhost');

$runBench('testing_client_get_json', 'testing', 'TestClient GET route returning JSON', static function () use ($client): void {
    $client->get('/users/42');
});

$runBench('testing_client_post_json', 'testing', 'TestClient POST JSON route through MiddlewareDispatcher', static function () use ($client): void {
    $client->postJson('/echo', ['name' => 'Alice', 'roles' => ['admin', 'user']]);
});

$runBench('testing_client_post_form', 'testing', 'TestClient POST form route through MiddlewareDispatcher', static function () use ($client): void {
    $client->post('/echo', ['name' => 'Alice', 'tags' => ['a', 'b']]);
});

$csrfClient = TestClient::fromRouter(
    $router,
    baseUri: 'http://localhost',
    csrfEndpoint: '/csrf',
    autoCsrf: true,
);

$runBench('testing_client_csrf_auto_fetch', 'testing', 'TestClient POST JSON with CSRF auto-fetch (2 requests)', static function () use ($csrfClient): void {
    $csrfClient->withCsrfToken(null);
    $csrfClient->postJson('/json', ['value' => 1]);
});

$jsonResponse = new TestResponse(new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"ok":true,"data":{"id":42,"items":[{"name":"Widget","tags":["a","b"]},{"name":"Gadget"}],"nested":{"value":"found"}}}',
));

$runBench('testing_response_json_dot_path', 'testing', 'TestResponse::json nested dot path', static function () use ($jsonResponse): void {
    $jsonResponse->json('data.items.0.tags.1');
});

$runBench('testing_response_assertions', 'testing', 'ResponseAssertions assertStatus + assertJsonPath', static function () use ($jsonResponse): void {
    ResponseAssertions::assertStatus($jsonResponse, 200);
    ResponseAssertions::assertJsonPath($jsonResponse, 'data.nested.value', 'found');
});

$fakeClient = new FakeHttpClient();
$fakeClient
    ->on('GET', 'https://api.example.com/users/42', '{"id":42}')
    ->on('POST', 'https://api.example.com/users', new Response(201, ['Content-Type' => 'application/json'], '{"created":true}'))
    ->on('ANY', 'https://api.example.com/any', 'any')
    ->on('GET', 'https://api.example.com/users/*', 'wildcard')
    ->on('GET', static fn (RequestInterface $request): bool => str_ends_with($request->getUri()->getPath(), '/predicate'), 'predicate');

$runBench('testing_fake_http_routing', 'testing', 'FakeHttpClient route match + request recording', static function () use ($fakeClient): void {
    $fakeClient->sendRequest(new Request('GET', 'https://api.example.com/users/42'));
});

$queueClient = new FakeHttpClient();
$queueClient->on('GET', 'https://api.example.com/fallback', 'route');

$runBench('testing_fake_http_queue', 'testing', 'FakeHttpClient queue enqueue + send', static function () use ($queueClient): void {
    $queueClient->queue('queued-response');
    $queueClient->sendRequest(new Request('GET', 'https://api.example.com/fallback'));
});

$clock = new TestClock(1_700_000_000);

$runBench('testing_test_clock', 'testing', 'TestClock now + advance + rewind', static function () use ($clock): void {
    $clock->now();
    $clock->advance(1);
    $clock->rewind(1);
});

$kit = new AuthTestKit(new TestClock(1_700_000_000));
$user = $kit->createUser('u-1', 'password', ['admin'], ['posts.update']);
$authRouter = new Router();
$authRouter->get('/me', static function (ServerRequestInterface $request): ResponseInterface {
    $context = AuthMiddleware::contextFromRequest($request);

    return new Response(
        $context !== null && $context->isAuthenticated() ? 200 : 401,
        ['Content-Type' => 'application/json'],
        $context !== null && $context->isAuthenticated()
            ? '{"id":"' . $context->id() . '","roles":["admin"]}'
            : '{"error":"unauthenticated"}',
    );
});
$authClient = TestClient::fromRouter(
    $authRouter,
    [
        new CookieMiddleware(),
        $kit->sessions()->middleware(),
        new AuthMiddleware($kit->manager()),
    ],
    baseUri: 'http://localhost',
    clock: $kit->clock(),
)->withAuth($kit);

$runBench('testing_auth_login_as_request', 'testing', 'AuthTestKit loginAs + TestClient GET via AuthMiddleware', static function () use ($authClient, $user): void {
    $authClient->loginAs($user);
    $authClient->get('/me');
});

$mailerTester = new FakeMailer();
$mailerTester->message()
    ->to('user@example.com')
    ->subject('Reset password')
    ->text("Reset your password: https://app.example.com/reset?token=text-token-1234567890abcdef1234567890.,\nThanks!")
    ->html(
        '<p>Click <a href="https://app.example.com/reset?token=html-token-1234567890abcdef1234567890&amp;source=email">reset</a></p>'
        . '<p>Or <a href="/relative/reset?token=relative-token-1234567890abcdef1234567890">here</a></p>'
        . '<p><a href="mailto:support@example.com">support</a> <a href="#top">top</a></p>',
    )
    ->send();

$runBench('testing_mailer_tester_last_links', 'testing', 'MailerTester last + extractLinks from text/html', static function () use ($mailerTester): void {
    $mailerTester->last();
    $mailerTester->extractLinks();
});

$runBench('testing_mailer_tester_tokens', 'testing', 'MailerTester extractTokens regex scan', static function () use ($mailerTester): void {
    $mailerTester->extractTokens();
});
