<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;
use Renesans\Testing\PhpUnit\FakeHttpClient;
use Renesans\Testing\FakeHttpClientException;

final class FakeHttpClientTest extends TestCase
{
    #[Test]
    public function itMatchesRoutesByMethodAndExactOrWildcardUrl(): void
    {
        $template = new Response(200, ['Content-Type' => 'application/json', 'X-Template' => 'yes'], new Stream('{"ok":true}'));
        $client = new FakeHttpClient();
        $client
            ->on('GET', 'https://api.example.com/users', $template)
            ->on('POST', 'https://api.example.com/users/*', static fn (RequestInterface $request): ResponseInterface => new Response(
                201,
                ['Content-Type' => 'application/json', 'X-Path' => $request->getUri()->getPath()],
                '{"created":true}',
            ))
            ->on('ANY', 'https://api.example.com/any', 'any-body')
            ->on('*', static fn (RequestInterface $request): bool => str_ends_with($request->getUri()->getPath(), '/predicate'), new Response(204));

        $users = $client->sendRequest(new Request('GET', 'https://api.example.com/users'));
        self::assertSame(200, $users->getStatusCode());
        self::assertSame('{"ok":true}', (string) $users->getBody());
        self::assertSame('yes', $users->getHeaderLine('X-Template'));
        self::assertSame('{"ok":true}', (string) $users->getBody());

        $created = $client->sendRequest(new Request('POST', 'https://api.example.com/users/42'));
        self::assertSame(201, $created->getStatusCode());
        self::assertSame('/users/42', $created->getHeaderLine('X-Path'));
        self::assertSame('{"created":true}', (string) $created->getBody());

        $any = $client->sendRequest(new Request('DELETE', 'https://api.example.com/any'));
        self::assertSame(200, $any->getStatusCode());
        self::assertSame('any-body', (string) $any->getBody());

        $predicate = $client->sendRequest(new Request('PATCH', 'https://api.example.com/check/predicate'));
        self::assertSame(204, $predicate->getStatusCode());

        self::assertCount(4, $client->requests());
        self::assertSame(4, $client->requestCount());
        $lastRequest = $client->lastRequest();
        self::assertNotNull($lastRequest);
        self::assertSame('PATCH', $lastRequest->getMethod());
        self::assertSame('https://api.example.com/check/predicate', (string) $lastRequest->getUri());
    }

    #[Test]
    public function itQueuesResponsesBeforeRoutesAndSupportsResponseShapes(): void
    {
        $client = new FakeHttpClient();
        $client
            ->on('GET', 'https://api.example.com/resource', new Response(200, [], 'route'))
            ->queue('queued-string')
            ->queue(new Response(202, ['X-Queued' => 'yes'], 'queued-response'))
            ->queue(static fn (RequestInterface $request): array => [
                'status' => 206,
                'headers' => ['Content-Type' => 'text/plain', 'X-Multi' => ['a', 'b']],
                'body' => 'queued:' . $request->getHeaderLine('X-Request'),
            ])
            ->queue(static fn (RequestInterface $request): ResponseInterface => new Response(
                203,
                ['X-Body' => (string) $request->getBody()],
                'queued-callable-response',
            ));

        $first = $client->sendRequest(new Request('GET', 'https://api.example.com/resource'));
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('queued-string', (string) $first->getBody());

        $second = $client->sendRequest(new Request('GET', 'https://api.example.com/resource'));
        self::assertSame(202, $second->getStatusCode());
        self::assertSame('yes', $second->getHeaderLine('X-Queued'));
        self::assertSame('queued-response', (string) $second->getBody());

        $third = $client->sendRequest(new Request('GET', 'https://api.example.com/resource', ['X-Request' => 'header']));
        self::assertSame(206, $third->getStatusCode());
        self::assertSame('text/plain', $third->getHeaderLine('Content-Type'));
        self::assertSame(['a', 'b'], $third->getHeader('X-Multi'));
        self::assertSame('queued:header', (string) $third->getBody());

        $fourth = $client->sendRequest(new Request('POST', 'https://api.example.com/resource', [], 'payload'));
        self::assertSame(203, $fourth->getStatusCode());
        self::assertSame('payload', $fourth->getHeaderLine('X-Body'));
        self::assertSame('queued-callable-response', (string) $fourth->getBody());

        $fifth = $client->sendRequest(new Request('GET', 'https://api.example.com/resource'));
        self::assertSame(200, $fifth->getStatusCode());
        self::assertSame('route', (string) $fifth->getBody());
    }

    #[Test]
    public function itRecordsRequestsWithBodyAndHeadersForAssertions(): void
    {
        $seenBody = null;
        $client = new FakeHttpClient();
        $client->on('POST', 'https://api.example.com/items', static function (RequestInterface $request) use (&$seenBody): array {
            $seenBody = (string) $request->getBody();

            return ['status' => 200, 'body' => 'ok'];
        });

        $request = new Request(
            'POST',
            'https://api.example.com/items?dry=1',
            ['Content-Type' => 'application/json', 'X-Trace' => 'trace-1'],
            '{"name":"Widget"}',
        );
        $response = $client->sendRequest($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"name":"Widget"}', $seenBody);
        self::assertCount(1, $client->requests());
        $recorded = $client->requests()[0];
        self::assertSame('POST', $recorded->getMethod());
        self::assertSame('https://api.example.com/items?dry=1', (string) $recorded->getUri());
        self::assertSame('application/json', $recorded->getHeaderLine('Content-Type'));
        self::assertSame('trace-1', $recorded->getHeaderLine('X-Trace'));
        $firstBody = (string) $recorded->getBody();
        self::assertSame('{"name":"Widget"}', $firstBody);
        $secondBody = (string) $recorded->getBody();
        self::assertSame($firstBody, $secondBody);

        $client->assertSent(static function (RequestInterface $request): bool {
            return $request->getMethod() === 'POST'
                && str_contains((string) $request->getBody(), 'Widget')
                && $request->getHeaderLine('X-Trace') === 'trace-1';
        });
        $client->assertRequest('POST', 'https://api.example.com/items*');
        $client->assertRequest('any', static fn (RequestInterface $request): bool => $request->getUri()->getQuery() === 'dry=1');
        $client->assertNotSent('GET', 'https://api.example.com/items*');
        $client->assertSentCount(1);
    }

    #[Test]
    public function assertionFailuresAndMissingResponsesThrowDescriptiveErrors(): void
    {
        $client = new FakeHttpClient();
        $client->assertNothingSent();
        $client->assertSentCount(0);

        try {
            $client->sendRequest(new Request('GET', 'https://api.example.com/missing'));
            self::fail('Expected FakeHttpClientException');
        } catch (FakeHttpClientException $error) {
            self::assertInstanceOf(ClientExceptionInterface::class, $error);
            self::assertStringContainsString('No fake HTTP response registered for GET https://api.example.com/missing', $error->getMessage());
        }

        $client->on('GET', 'https://api.example.com/existing', 'ok');
        $client->sendRequest(new Request('GET', 'https://api.example.com/existing'));

        $this->assertAssertionFails(
            static fn () => $client->assertNothingSent(),
            'Expected no fake HTTP requests to have been sent',
        );
        $this->assertAssertionFails(
            static fn () => $client->assertSent(static fn (): bool => false),
            'Sent 2 request(s): GET https://api.example.com/missing; GET https://api.example.com/existing',
        );
        $this->assertAssertionFails(
            static fn () => $client->assertRequest('POST', 'https://api.example.com/existing'),
            'Expected fake HTTP request POST https://api.example.com/existing',
        );
        $this->assertAssertionFails(
            static fn () => $client->assertNotSent('GET', 'https://api.example.com/existing'),
            'Unexpected fake HTTP request GET https://api.example.com/existing',
        );
        $this->assertAssertionFails(
            static fn () => $client->assertSentCount(3),
            'Sent 2 request(s): GET https://api.example.com/missing; GET https://api.example.com/existing',
        );
    }

    #[Test]
    public function itValidatesCallableResponsesAndWrapsCallbackFailures(): void
    {
        $client = new FakeHttpClient();
        $client
            ->on('GET', 'https://api.example.com/bad-status', static fn (): array => ['status' => '200'])
            ->on('GET', 'https://api.example.com/bad-headers', static fn (): array => ['headers' => 'nope'])
            ->on('GET', 'https://api.example.com/bad-header-name', static fn (): array => ['headers' => [0 => 'value']])
            ->on('GET', 'https://api.example.com/bad-header-value', static fn (): array => ['headers' => ['X-Test' => 123]])
            ->on('GET', 'https://api.example.com/bad-header-list', static fn (): array => ['headers' => ['X-Test' => ['ok', 123]]])
            ->on('GET', 'https://api.example.com/bad-body', static fn (): array => ['body' => ['not-string']])
            ->on('GET', 'https://api.example.com/bad-result', static fn (): int => 123)
            ->on('GET', 'https://api.example.com/throws', static function (): ResponseInterface {
                throw new \RuntimeException('boom');
            });

        foreach ([
            '/bad-status' => 'status',
            '/bad-headers' => 'headers',
            '/bad-header-name' => 'header names',
            '/bad-header-value' => 'header values',
            '/bad-header-list' => 'header values',
            '/bad-body' => 'body',
            '/bad-result' => 'must return',
            '/throws' => 'boom',
        ] as $path => $fragment) {
            try {
                $client->sendRequest(new Request('GET', 'https://api.example.com' . $path));
                self::fail('Expected FakeHttpClientException for ' . $path);
            } catch (FakeHttpClientException $error) {
                self::assertInstanceOf(ClientExceptionInterface::class, $error);
                self::assertStringContainsString($fragment, $error->getMessage());
            }
        }
    }

    #[Test]
    public function itClearsAndResetsRecordedRequestsQueueAndRoutes(): void
    {
        $client = new FakeHttpClient();
        $client
            ->on('GET', 'https://api.example.com/one', 'route-one')
            ->queue('queued');

        self::assertSame('queued', (string) $client->sendRequest(new Request('GET', 'https://api.example.com/one'))->getBody());
        self::assertSame('route-one', (string) $client->sendRequest(new Request('GET', 'https://api.example.com/one'))->getBody());
        self::assertCount(2, $client->requests());

        $client->clear();
        self::assertSame([], $client->requests());
        self::assertNull($client->lastRequest());
        self::assertSame(0, $client->requestCount());
        self::assertSame('route-one', (string) $client->sendRequest(new Request('GET', 'https://api.example.com/one'))->getBody());

        $client->clearRequests();
        self::assertSame([], $client->requests());

        $client->on('GET', 'https://api.example.com/two', 'route-two');
        $client->reset();

        try {
            $client->sendRequest(new Request('GET', 'https://api.example.com/two'));
            self::fail('Expected FakeHttpClientException');
        } catch (FakeHttpClientException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itMatchesRoutesWithoutQueryAndKeepsLiteralQueryRoutesExact(): void
    {
        $client = new FakeHttpClient();
        $client
            ->on('GET', 'https://api.example.com/items', 'without-query')
            ->on('GET', 'https://api.example.com/literal?x=1', 'exact-query')
            ->on('GET', 'https://api.example.com/wild/*', 'wildcard');

        $withoutQuery = $client->sendRequest(new Request('GET', 'https://api.example.com/items?page=2'));
        self::assertSame('without-query', (string) $withoutQuery->getBody());

        $exact = $client->sendRequest(new Request('GET', 'https://api.example.com/literal?x=1'));
        self::assertSame('exact-query', (string) $exact->getBody());

        try {
            $client->sendRequest(new Request('GET', 'https://api.example.com/literal?x=2'));
            self::fail('Expected FakeHttpClientException');
        } catch (FakeHttpClientException) {
            self::addToAssertionCount(1);
        }

        $wildcard = $client->sendRequest(new Request('GET', 'https://api.example.com/wild/path?q=1'));
        self::assertSame('wildcard', (string) $wildcard->getBody());
        self::assertSame('https://api.example.com/wild/path?q=1', (string) $client->lastRequest()?->getUri());
    }

    #[Test]
    public function itIsolatesRecordedRequestBodyFromRouteCallbacks(): void
    {
        $client = new FakeHttpClient();
        $client->on('POST', 'https://api.example.com/consume', static function (RequestInterface $request): string {
            $consumed = (string) $request->getBody();
            $request->getBody()->getContents();

            return $consumed;
        });

        $response = $client->sendRequest(new Request('POST', 'https://api.example.com/consume', [], 'payload'));
        self::assertSame('payload', (string) $response->getBody());
        self::assertSame('payload', (string) $client->lastRequest()?->getBody());
        $client->assertRequest('POST', 'https://api.example.com/consume');

        $client->assertSent(static function (RequestInterface $request): bool {
            return (string) $request->getBody() === 'payload';
        });
    }

    private function assertAssertionFails(callable $callback, string $expectedFragment): void
    {
        try {
            $callback();
            self::fail('Expected AssertionFailedError');
        } catch (AssertionFailedError $error) {
            self::assertStringContainsString($expectedFragment, $error->getMessage());
        }
    }
}
