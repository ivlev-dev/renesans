<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\Message\Response;
use Renesans\Webhooks\DeliveryResult;
use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;
use Renesans\Webhooks\Exception\WebhookDeliveryException;
use Renesans\Webhooks\Exception\WebhookUrlBlockedException;
use Renesans\Webhooks\InMemoryWebhookDeliveryStore;
use Renesans\Webhooks\InMemoryWebhookQueue;
use Renesans\Webhooks\InMemoryWebhookStore;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\WebhookConsumerVerifier;
use Renesans\Webhooks\WebhookDeliveryJob;
use Renesans\Webhooks\WebhookDeliveryJobHandler;
use Renesans\Webhooks\WebhookDeliveryPolicy;
use Renesans\Webhooks\WebhookDeliveryRecord;
use Renesans\Webhooks\WebhookDispatcher;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookEventBridge;
use Renesans\Webhooks\WebhookSecret;
use Renesans\Webhooks\WebhookSigner;
use Renesans\Webhooks\WebhookStoreInterface;
use Renesans\Webhooks\WebhookUrlPolicyInterface;
use Renesans\Webhooks\Tests\Support\CountingStream;
use Renesans\Webhooks\Tests\Support\FakeHttpClient;
use Renesans\Webhooks\Tests\Support\FakeHttpException;
use RuntimeException;

final class WebhookDispatcherTest extends TestCase
{
    /**
     * @param list<string> $events
     * @param array<string, string> $headers
     */
    private function endpoint(
        string $id = 'ep-1',
        array $events = ['user.*'],
        bool $enabled = true,
        array $headers = ['X-Custom' => 'custom-value'],
        ?WebhookSecret $secret = null,
    ): WebhookEndpoint {
        return new WebhookEndpoint(
            id: $id,
            url: 'https://hooks.example.com/' . $id,
            secret: $secret ?? new WebhookSecret(str_repeat('s', 32)),
            events: $events,
            enabled: $enabled,
            headers: $headers,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function policy(array $overrides = []): WebhookDeliveryPolicy
    {
        return new WebhookDeliveryPolicy(...array_merge([
            'maxAttempts' => 3,
            'baseDelaySeconds' => 10,
            'maxDelaySeconds' => 100,
            'multiplier' => 2.0,
            'jitterRatio' => 0.0,
            'maxResponseBytes' => 1024,
            'responseSnippetBytes' => 128,
        ], $overrides));
    }

    /**
     * @return array{dispatcher: WebhookDispatcher, store: InMemoryWebhookStore, delivery: InMemoryWebhookDeliveryStore, http: FakeHttpClient, clock: \stdClass, delays: \stdClass}
     */
    private function dispatcher(
        ?InMemoryWebhookStore $store = null,
        ?FakeHttpClient $http = null,
        ?WebhookDeliveryPolicy $policy = null,
        ?WebhookUrlPolicyInterface $urlPolicy = null,
    ): array {
        $store ??= new InMemoryWebhookStore();
        $http ??= new FakeHttpClient();
        $delivery = new InMemoryWebhookDeliveryStore();
        $clock = new \stdClass();
        $clock->now = 1700000000;
        $delays = new \stdClass();
        $delays->items = [];

        $dispatcher = new WebhookDispatcher(
            store: $store,
            deliveryStore: $delivery,
            httpClient: $http,
            policy: $policy ?? $this->policy(),
            signer: new WebhookSigner(),
            urlPolicy: $urlPolicy ?? new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: static function () use ($clock): int {
                /** @var \stdClass $clock */
                return (int) $clock->now;
            },
            sleeper: static function (int $seconds) use ($clock, $delays): void {
                /** @var \stdClass $clock */
                $delays->items[] = $seconds;
                $clock->now = (int) $clock->now + $seconds;
            },
        );

        return [
            'dispatcher' => $dispatcher,
            'store' => $store,
            'delivery' => $delivery,
            'http' => $http,
            'clock' => $clock,
            'delays' => $delays,
        ];
    }

    private function ok(string $body = 'OK', int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'text/plain'], $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function decoded(RequestInterface $request): array
    {
        $decoded = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    #[Test]
    public function dispatchesSignedPayloadWithRequiredAndCustomHeaders(): void
    {
        $endpoint = $this->endpoint();
        $ctx = $this->dispatcher(http: new FakeHttpClient($this->ok('delivered')));
        $ctx['store']->save($endpoint);

        $results = $ctx['dispatcher']->dispatch('user.created', ['id' => 7, 'name' => 'Ann']);

        self::assertCount(1, $results);
        $result = $results[0];
        self::assertInstanceOf(DeliveryResult::class, $result);
        self::assertTrue($result->success);
        self::assertTrue($result->isSuccess());
        self::assertSame(200, $result->statusCode);
        self::assertSame(1, $result->attempts);
        self::assertSame(3, $result->maxAttempts);
        self::assertSame('ep-1', $result->endpointId);
        self::assertSame('user.created', $result->event);
        self::assertSame('delivered', $result->responseSnippet);
        self::assertNull($result->error);
        self::assertFalse($result->retryable);
        self::assertTrue($result->terminal);
        self::assertNull($result->nextAttemptAt);
        self::assertGreaterThanOrEqual(0.0, $result->durationMs);
        self::assertSame(0, $ctx['delivery']->count());

        $request = $ctx['http']->lastRequest();
        self::assertNotNull($request);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://hooks.example.com/ep-1', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame('Renesans Webhooks/0.1', $request->getHeaderLine('User-Agent'));
        self::assertSame('custom-value', $request->getHeaderLine('X-Custom'));
        self::assertSame('user.created', $request->getHeaderLine('X-Webhook-Event'));
        self::assertSame('1700000000', $request->getHeaderLine('X-Webhook-Timestamp'));

        $body = (string) $request->getBody();
        $payload = $this->decoded($request);
        $webhookId = $request->getHeaderLine('X-Webhook-Id');
        self::assertNotSame('', $webhookId);
        self::assertSame($webhookId, $payload['id']);
        self::assertSame($webhookId, $result->webhookId);
        self::assertSame('user.created', $payload['event']);
        self::assertSame(1700000000, $payload['created_at']);
        self::assertSame(['id' => 7, 'name' => 'Ann'], $payload['data']);

        $signer = new WebhookSigner();
        self::assertTrue($signer->verify(
            $endpoint->secret,
            $webhookId,
            $body,
            $request->getHeaderLine('X-Webhook-Timestamp'),
            $request->getHeaderLine('X-Webhook-Signature'),
            1700000000,
        ));

        $verifier = new WebhookConsumerVerifier(
            $endpoint->secret,
            $signer,
            300,
            static fn (): int => 1700000000,
            allowInMemoryReplayStore: true,
        );
        self::assertTrue($verifier->verify($body, [
            'X-Webhook-Id' => $request->getHeaderLine('X-Webhook-Id'),
            'X-Webhook-Timestamp' => $request->getHeaderLine('X-Webhook-Timestamp'),
            'X-Webhook-Signature' => $request->getHeaderLine('X-Webhook-Signature'),
        ]));

        $array = $result->toArray();
        self::assertTrue($array['success']);
        self::assertSame($result->deliveryId, $array['delivery_id']);
    }

    #[Test]
    public function respectsExplicitWebhookIdDeliveryIdAndMaxAttemptsOptions(): void
    {
        $ctx = $this->dispatcher(http: new FakeHttpClient($this->ok()));
        $ctx['store']->save($this->endpoint());

        $results = $ctx['dispatcher']->dispatch('user.created', ['id' => 1], [
            'webhookId' => 'evt_custom-1',
            'deliveryId' => 'del-1',
            'maxAttempts' => 1,
        ]);

        self::assertCount(1, $results);
        self::assertSame('del-1', $results[0]->deliveryId);
        self::assertSame('evt_custom-1', $results[0]->webhookId);
        self::assertSame(1, $results[0]->maxAttempts);

        $request = $ctx['http']->lastRequest();
        self::assertNotNull($request);
        self::assertSame('evt_custom-1', $request->getHeaderLine('X-Webhook-Id'));
        self::assertSame('evt_custom-1', $this->decoded($request)['id']);

        foreach ([
            ['webhookId' => 123],
            ['webhookId' => 'bad id'],
            ['deliveryId' => ''],
            ['deliveryId' => 5],
            ['maxAttempts' => 0],
            ['maxAttempts' => 21],
            ['maxAttempts' => '3'],
        ] as $options) {
            try {
                $ctx['dispatcher']->dispatch('user.created', [], $options);
                self::fail('Expected InvalidArgumentException for options');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function returnsEmptyWhenNoEnabledEndpointMatches(): void
    {
        $ctx = $this->dispatcher(http: new FakeHttpClient());
        $ctx['store']->save($this->endpoint('ep-disabled', ['user.*'], enabled: false));
        $ctx['store']->save($this->endpoint('ep-other', ['order.*']));

        self::assertSame([], $ctx['dispatcher']->dispatch('user.created', ['id' => 1]));

        $empty = $this->dispatcher(http: new FakeHttpClient());
        self::assertSame([], $empty['dispatcher']->dispatch('user.created', ['id' => 1]));

        // Also with wildcard and disabled.
        self::assertSame([], $ctx['dispatcher']->dispatch('invoice.paid', ['id' => 2]));
        self::assertSame(0, $ctx['http']->requestCount());
    }

    #[Test]
    public function deliversToEachMatchingEndpointWithIndependentSecretsAndSuffixedDeliveryIds(): void
    {
        $store = new InMemoryWebhookStore();
        $secretA = new WebhookSecret(str_repeat('a', 32));
        $secretB = new WebhookSecret(str_repeat('b', 32));
        $a = $this->endpoint('ep-a', ['user.*'], secret: $secretA);
        $b = $this->endpoint('ep-b', ['user.created'], secret: $secretB);
        $c = $this->endpoint('ep-c', ['*'], enabled: false, secret: $secretA);
        $store->save($b);
        $store->save($c);
        $store->save($a);

        $http = new FakeHttpClient($this->ok('a', 200), $this->ok('b', 201));
        $ctx = $this->dispatcher(store: $store, http: $http);

        $results = $ctx['dispatcher']->dispatch('user.created', ['id' => 9], ['deliveryId' => 'base-1']);

        self::assertCount(2, $results);
        self::assertSame('base-1:ep-a', $results[0]->deliveryId);
        self::assertSame('base-1:ep-b', $results[1]->deliveryId);
        self::assertSame($results[0]->webhookId, $results[1]->webhookId);
        self::assertSame(200, $results[0]->statusCode);
        self::assertSame(201, $results[1]->statusCode);
        self::assertSame(2, $http->requestCount());

        $requests = $http->requests();
        foreach ([$a, $b] as $index => $endpoint) {
            $request = $requests[$index];
            self::assertSame('https://hooks.example.com/' . $endpoint->id, (string) $request->getUri());
            $body = (string) $request->getBody();
            self::assertTrue((new WebhookSigner())->verify(
                $endpoint->secret,
                $request->getHeaderLine('X-Webhook-Id'),
                $body,
                $request->getHeaderLine('X-Webhook-Timestamp'),
                $request->getHeaderLine('X-Webhook-Signature'),
                1700000000,
            ));
            self::assertFalse((new WebhookSigner())->verify(
                $endpoint->secret === $secretA ? $secretB : $secretA,
                $request->getHeaderLine('X-Webhook-Id'),
                $body,
                $request->getHeaderLine('X-Webhook-Timestamp'),
                $request->getHeaderLine('X-Webhook-Signature'),
                1700000000,
            ));
        }
    }

    #[Test]
    public function retriesTransientFailureThenSucceedsUsingBackoffClock(): void
    {
        $endpoint = $this->endpoint();
        $http = new FakeHttpClient($this->ok('fail', 500), $this->ok('recovered', 200));
        $ctx = $this->dispatcher(http: $http);
        $ctx['store']->save($endpoint);

        $results = $ctx['dispatcher']->dispatch('user.created', ['id' => 1]);

        self::assertCount(1, $results);
        $result = $results[0];
        self::assertTrue($result->success);
        self::assertSame(200, $result->statusCode);
        self::assertSame(2, $result->attempts);
        self::assertSame(3, $result->maxAttempts);
        self::assertSame('recovered', $result->responseSnippet);
        self::assertSame([10], $ctx['delays']->items);
        self::assertSame(1700000010, $ctx['clock']->now);
        self::assertSame(2, $http->requestCount());
        self::assertSame(0, $ctx['delivery']->count());

        $requests = $http->requests();
        self::assertSame('1700000000', $requests[0]->getHeaderLine('X-Webhook-Timestamp'));
        self::assertSame('1700000010', $requests[1]->getHeaderLine('X-Webhook-Timestamp'));
        self::assertSame((string) $requests[0]->getBody(), (string) $requests[1]->getBody());
        self::assertSame($requests[0]->getHeaderLine('X-Webhook-Id'), $requests[1]->getHeaderLine('X-Webhook-Id'));

        $signer = new WebhookSigner();
        self::assertTrue($signer->verify(
            $endpoint->secret,
            $requests[1]->getHeaderLine('X-Webhook-Id'),
            (string) $requests[1]->getBody(),
            '1700000010',
            $requests[1]->getHeaderLine('X-Webhook-Signature'),
            1700000010,
        ));
    }

    #[Test]
    public function persistsDeadLetterAfterExhaustingRetries(): void
    {
        $endpoint = $this->endpoint();
        $http = new FakeHttpClient(
            $this->ok('first', 503),
            new Response(502, [], 'second'),
            new Response(500, [], 'oops'),
        );
        $ctx = $this->dispatcher(http: $http);
        $ctx['store']->save($endpoint);

        $results = $ctx['dispatcher']->dispatch('user.created', ['id' => 5]);
        $result = $results[0];

        self::assertFalse($result->success);
        self::assertSame(500, $result->statusCode);
        self::assertSame(3, $result->attempts);
        self::assertSame(3, $result->maxAttempts);
        self::assertSame('Webhook endpoint responded with HTTP 500', $result->error);
        self::assertSame('oops', $result->responseSnippet);
        self::assertTrue($result->retryable);
        self::assertTrue($result->terminal);
        self::assertNull($result->nextAttemptAt);
        self::assertSame([10, 20], $ctx['delays']->items);
        self::assertSame(1700000030, $ctx['clock']->now);
        self::assertSame(3, $http->requestCount());

        self::assertSame(1, $ctx['delivery']->count());
        $record = $ctx['delivery']->find($result->deliveryId);
        self::assertNotNull($record);
        self::assertSame('ep-1', $record->endpointId);
        self::assertSame(3, $record->attempts);
        self::assertSame(3, $record->maxAttempts);
        self::assertTrue($record->terminal);
        self::assertSame(0, $record->nextAttemptAt);
        self::assertSame(500, $record->lastStatusCode);
        self::assertSame('Webhook endpoint responded with HTTP 500', $record->lastError);
        self::assertSame('oops', $record->lastResponseSnippet);
        self::assertSame(1700000000, $record->createdAt);
        self::assertSame(1700000030, $record->updatedAt);
        self::assertSame((string) $http->lastRequest()?->getBody(), $record->payload);

        self::assertCount(1, $ctx['dispatcher']->listFailed());
        self::assertSame($record->deliveryId, $ctx['dispatcher']->listFailed()[0]->deliveryId);
        self::assertTrue($ctx['dispatcher']->deleteFailed($record->deliveryId));
        self::assertFalse($ctx['dispatcher']->deleteFailed($record->deliveryId));
        self::assertSame(0, $ctx['delivery']->count());
    }

    #[Test]
    public function rejectsRedirectToInternalLocationWithoutSecondRequest(): void
    {
        $http = new FakeHttpClient(
            new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data'], 'moved'),
            $this->ok('must-not-be-used'),
        );
        $ctx = $this->dispatcher(http: $http);
        $ctx['store']->save($this->endpoint());

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertFalse($result->success);
        self::assertSame(302, $result->statusCode);
        self::assertSame(1, $result->attempts);
        self::assertFalse($result->retryable);
        self::assertTrue($result->terminal);
        self::assertStringContainsString('redirect', $result->error ?? '');
        self::assertSame(1, $http->requestCount());
        self::assertSame([], $ctx['delays']->items);
    }

    #[Test]
    public function rejectsUnsafePsr18ClientByDefaultAndAllowsExplicitUnsafeOptIn(): void
    {
        $unsafe = new class () implements ClientInterface {
            public int $calls = 0;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls++;

                return new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data'], 'moved');
            }
        };
        $store = new InMemoryWebhookStore();
        $store->save($this->endpoint());

        try {
            new WebhookDispatcher(
                store: $store,
                deliveryStore: new InMemoryWebhookDeliveryStore(),
                httpClient: $unsafe,
                policy: $this->policy(),
                urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true),
            );
            self::fail('Expected InvalidArgumentException for unsafe PSR-18 client');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('SafeWebhookHttpClientInterface', $error->getMessage());
            self::assertStringContainsString('allowUnsafeRedirectingClient', $error->getMessage());
        }

        self::assertSame(0, $unsafe->calls);

        $dispatcher = new WebhookDispatcher(
            store: $store,
            deliveryStore: new InMemoryWebhookDeliveryStore(),
            httpClient: $unsafe,
            policy: $this->policy(),
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true),
            sleeper: static function (int $seconds): void {
            },
            allowUnsafeRedirectingClient: true,
        );
        $result = $dispatcher->dispatch('user.created', ['id' => 1])[0];

        self::assertFalse($result->success);
        self::assertSame(302, $result->statusCode);
        self::assertSame(1, $result->attempts);
        self::assertFalse($result->retryable);
        self::assertTrue($result->terminal);
        self::assertStringContainsString('redirect', $result->error ?? '');
        self::assertSame(1, $unsafe->calls);
    }

    #[Test]
    public function blocksWebhookWhoseDnsAnswerIsPrivateBeforeAnyRequest(): void
    {
        $policy = new SafeWebhookUrlPolicy(dnsResolver: static fn (string $host): array => ['169.254.169.254']);
        $http = new FakeHttpClient($this->ok('must-not-be-used'));
        $ctx = $this->dispatcher(http: $http, urlPolicy: $policy);
        $ctx['store']->save($this->endpoint());

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertFalse($result->success);
        self::assertNull($result->statusCode);
        self::assertSame(1, $result->attempts);
        self::assertFalse($result->retryable);
        self::assertTrue($result->terminal);
        self::assertStringContainsString('blocked', $result->error ?? '');
        self::assertSame(0, $http->requestCount());
        self::assertSame([], $ctx['delays']->items);
    }

    #[Test]
    public function blocksMetadataDnsAnswerEvenWhenPrivateAddressesAreAllowed(): void
    {
        $policy = new SafeWebhookUrlPolicy(
            allowPrivate: true,
            dnsResolver: static fn (string $host): array => ['169.254.169.254'],
        );
        $http = new FakeHttpClient($this->ok('must-not-be-used'));
        $ctx = $this->dispatcher(http: $http, urlPolicy: $policy);
        $ctx['store']->save($this->endpoint());

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertFalse($result->success);
        self::assertSame(1, $result->attempts);
        self::assertFalse($result->retryable);
        self::assertTrue($result->terminal);
        self::assertSame(0, $http->requestCount());
        self::assertSame([], $ctx['delays']->items);
    }

    #[Test]
    public function retriesTransientDnsResolutionFailureThenSucceeds(): void
    {
        $calls = 0;
        $policy = new SafeWebhookUrlPolicy(
            dnsResolver: static function (string $host) use (&$calls): array {
                $calls++;

                if ($calls === 1) {
                    throw new RuntimeException('DNS timeout');
                }

                return ['93.184.216.34'];
            },
        );
        $http = new FakeHttpClient($this->ok('recovered'));
        $ctx = $this->dispatcher(http: $http, urlPolicy: $policy);
        $ctx['store']->save($this->endpoint());

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertTrue($result->success);
        self::assertSame(2, $result->attempts);
        self::assertSame(200, $result->statusCode);
        self::assertSame(2, $calls);
        self::assertSame(1, $http->requestCount());
        self::assertSame([10], $ctx['delays']->items);
    }

    #[Test]
    public function retriesEmptyDnsResolutionThenSucceeds(): void
    {
        $calls = 0;
        $policy = new SafeWebhookUrlPolicy(
            dnsResolver: static function (string $host) use (&$calls): array {
                $calls++;

                return $calls === 1 ? [] : ['93.184.216.34'];
            },
        );
        $http = new FakeHttpClient($this->ok('recovered'));
        $ctx = $this->dispatcher(http: $http, urlPolicy: $policy);
        $ctx['store']->save($this->endpoint());

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertTrue($result->success);
        self::assertSame(2, $result->attempts);
        self::assertSame(2, $calls);
        self::assertSame([10], $ctx['delays']->items);
    }

    #[Test]
    public function transientDnsFailuresDeadLetterOnlyAfterRetryBudgetIsExhausted(): void
    {
        $policy = new SafeWebhookUrlPolicy(
            dnsResolver: static function (string $host): array {
                throw new RuntimeException('DNS timeout');
            },
        );
        $http = new FakeHttpClient($this->ok('must-not-be-used'));
        $ctx = $this->dispatcher(http: $http, urlPolicy: $policy);
        $ctx['store']->save($this->endpoint());

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertFalse($result->success);
        self::assertNull($result->statusCode);
        self::assertSame(3, $result->attempts);
        self::assertSame(3, $result->maxAttempts);
        self::assertTrue($result->retryable);
        self::assertTrue($result->terminal);
        self::assertNull($result->nextAttemptAt);
        self::assertStringContainsString('resolution failed', $result->error ?? '');
        self::assertStringContainsString('DNS resolution failed', $result->error ?? '');
        self::assertSame(0, $http->requestCount());
        self::assertSame([10, 20], $ctx['delays']->items);
        self::assertSame(1, $ctx['delivery']->count());

        $record = $ctx['delivery']->find($result->deliveryId);
        self::assertNotNull($record);
        self::assertTrue($record->terminal);
        self::assertSame(3, $record->attempts);
        self::assertSame(0, $record->nextAttemptAt);
    }

    #[Test]
    public function schedulesRetryLaterInsteadOfBlockingOutsideCoroutine(): void
    {
        $store = new InMemoryWebhookStore();
        $store->save($this->endpoint());
        $delivery = new InMemoryWebhookDeliveryStore();
        $clock = new \stdClass();
        $clock->now = 1700000000;
        $http = new FakeHttpClient(
            new Response(500, [], 'temporary'),
            $this->ok('recovered'),
        );
        $dispatcher = new WebhookDispatcher(
            store: $store,
            deliveryStore: $delivery,
            httpClient: $http,
            policy: $this->policy([
                'maxAttempts' => 3,
                'baseDelaySeconds' => 3600,
                'maxDelaySeconds' => 604800,
            ]),
            signer: new WebhookSigner(),
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: static function () use ($clock): int {
                return (int) $clock->now;
            },
        );

        $startedAt = hrtime(true);
        $result = $dispatcher->dispatch('user.created', ['id' => 1])[0];
        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

        self::assertLessThan(1.0, $elapsedSeconds);
        self::assertFalse($result->success);
        self::assertSame(1, $result->attempts);
        self::assertTrue($result->retryable);
        self::assertFalse($result->terminal);
        self::assertSame(1700003600, $result->nextAttemptAt);
        self::assertSame(1, $http->requestCount());

        $record = $delivery->find($result->deliveryId);
        self::assertNotNull($record);
        self::assertFalse($record->terminal);
        self::assertSame(1700003600, $record->nextAttemptAt);
        self::assertSame(1, $record->attempts);

        $clock->now = 1700003600;
        $retryResults = $dispatcher->retryFailed();

        self::assertCount(1, $retryResults);
        self::assertTrue($retryResults[0]->success);
        self::assertSame(2, $retryResults[0]->attempts);
        self::assertSame(2, $http->requestCount());
        self::assertSame(0, $delivery->count());
    }

    #[Test]
    public function retryDelayInsideCoroutineDoesNotBlockEventLoop(): void
    {
        $store = new InMemoryWebhookStore();
        $store->save($this->endpoint());
        $delivery = new InMemoryWebhookDeliveryStore();
        $loop = new EventLoop();
        $timerFired = false;
        $retrySawTimer = false;
        $loop->delay(0.05, static function () use (&$timerFired): void {
            $timerFired = true;
        });
        $http = new FakeHttpClient(
            new Response(500, [], 'temporary'),
            static function (RequestInterface $request) use (&$timerFired, &$retrySawTimer): Response {
                $retrySawTimer = $timerFired;

                return new Response(200, [], 'recovered');
            },
        );
        $dispatcher = new WebhookDispatcher(
            store: $store,
            deliveryStore: $delivery,
            httpClient: $http,
            policy: $this->policy([
                'maxAttempts' => 2,
                'baseDelaySeconds' => 1,
                'maxDelaySeconds' => 10,
            ]),
            signer: new WebhookSigner(),
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: static fn (): int => 1700000000,
        );

        $future = Coroutine::createOn(
            $loop,
            static fn (): array => $dispatcher->dispatch('user.created', ['id' => 1]),
        )->getFuture();
        $deadline = hrtime(true) + 5_000_000_000;

        while (!$future->isSettled()) {
            if (hrtime(true) >= $deadline) {
                self::fail('Coroutine dispatch did not finish in time');
            }

            $loop->runOnce();
        }

        $results = $future->await();
        self::assertIsArray($results);
        self::assertCount(1, $results);
        self::assertInstanceOf(DeliveryResult::class, $results[0]);
        self::assertTrue($results[0]->success);
        self::assertSame(2, $results[0]->attempts);
        self::assertTrue($timerFired);
        self::assertTrue($retrySawTimer);
    }

    #[Test]
    public function doesNotRetryPermanent4xxOrRedirectResponses(): void
    {
        $http = new FakeHttpClient(
            $this->ok('bad request', 400),
            new Response(302, ['Location' => 'http://127.0.0.1/internal'], 'moved'),
        );
        $ctx = $this->dispatcher(http: $http);
        $ctx['store']->save($this->endpoint());

        $first = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];
        self::assertFalse($first->success);
        self::assertSame(400, $first->statusCode);
        self::assertSame('Webhook endpoint responded with HTTP 400', $first->error);
        self::assertSame(1, $first->attempts);
        self::assertFalse($first->retryable);
        self::assertTrue($first->terminal);
        self::assertSame(1, $http->requestCount());
        $firstRecord = $ctx['delivery']->find($first->deliveryId);
        self::assertNotNull($firstRecord);
        self::assertTrue($firstRecord->terminal);
        self::assertSame('bad request', $firstRecord->lastResponseSnippet);

        $second = $ctx['dispatcher']->dispatch('user.created', ['id' => 2])[0];
        self::assertFalse($second->success);
        self::assertSame(302, $second->statusCode);
        self::assertStringContainsString('redirect', $second->error ?? '');
        self::assertSame(1, $second->attempts);
        self::assertFalse($second->retryable);
        self::assertTrue($second->terminal);
        self::assertSame(2, $http->requestCount());
        self::assertSame([], $ctx['delays']->items);
    }

    #[Test]
    public function retries429And408AndNetworkErrors(): void
    {
        $http = new FakeHttpClient(
            $this->ok('rate limited', 429),
            $this->ok('timeout', 408),
            new FakeHttpException('connection reset by peer'),
            $this->ok('ok', 200),
        );
        $ctx = $this->dispatcher(http: $http, policy: $this->policy(['maxAttempts' => 4]));
        $ctx['store']->save($this->endpoint());

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertTrue($result->success);
        self::assertSame(4, $result->attempts);
        self::assertSame(200, $result->statusCode);
        self::assertSame([10, 20, 40], $ctx['delays']->items);
        self::assertSame(4, $http->requestCount());

        // Network failure exhausts retries without a status code.
        $networkHttp = new FakeHttpClient(
            new FakeHttpException('timed out connecting'),
            new FakeHttpException('dns failure'),
        );
        $networkCtx = $this->dispatcher(http: $networkHttp, policy: $this->policy(['maxAttempts' => 2]));
        $networkCtx['store']->save($this->endpoint());
        $failed = $networkCtx['dispatcher']->dispatch('user.created', ['id' => 2])[0];

        self::assertFalse($failed->success);
        self::assertNull($failed->statusCode);
        self::assertSame(2, $failed->attempts);
        self::assertSame('Webhook delivery failed: dns failure', $failed->error);
        self::assertTrue($failed->retryable);
        self::assertTrue($failed->terminal);
        self::assertSame(1, $networkCtx['delivery']->count());
    }

    #[Test]
    public function disablesEndpointOn410GoneUnlessConfiguredOtherwise(): void
    {
        $store = new InMemoryWebhookStore();
        $http = new FakeHttpClient($this->ok('gone', 410));
        $ctx = $this->dispatcher(store: $store, http: $http);
        $store->save($this->endpoint());

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertFalse($result->success);
        self::assertSame(410, $result->statusCode);
        self::assertSame('Webhook endpoint responded with HTTP 410 Gone', $result->error);
        self::assertFalse($result->retryable);
        self::assertTrue($result->terminal);
        self::assertSame(1, $result->attempts);
        self::assertSame(1, $http->requestCount());

        $updated = $store->find('ep-1');
        self::assertNotNull($updated);
        self::assertFalse($updated->enabled);
        self::assertSame(1700000000, $updated->updatedAt);

        self::assertSame([], $ctx['dispatcher']->dispatch('user.created', ['id' => 2]));
        self::assertSame(1, $http->requestCount());

        $storeKeep = new InMemoryWebhookStore();
        $ctxKeep = $this->dispatcher(
            store: $storeKeep,
            http: new FakeHttpClient($this->ok('gone', 410)),
            policy: $this->policy(['disableEndpointOnGone' => false]),
        );
        $storeKeep->save($this->endpoint('ep-keep'));
        $resultKeep = $ctxKeep['dispatcher']->dispatch('user.created', ['id' => 3])[0];
        self::assertFalse($resultKeep->success);
        self::assertTrue($storeKeep->find('ep-keep')?->enabled);
    }

    #[Test]
    public function blocksPrivateUrlsWithoutSendingRequests(): void
    {
        $ctx = $this->dispatcher(urlPolicy: new SafeWebhookUrlPolicy());
        $ctx['store']->save($this->endpoint('ep-private'));
        $private = new WebhookEndpoint(
            id: 'ep-private',
            url: 'http://127.0.0.1/hook',
            secret: WebhookSecret::generate(),
            events: ['user.*'],
        );
        $ctx['store']->save($private);

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertFalse($result->success);
        self::assertNull($result->statusCode);
        self::assertStringContainsString('blocked', strtolower($result->error ?? ''));
        self::assertFalse($result->retryable);
        self::assertTrue($result->terminal);
        self::assertSame(1, $result->attempts);
        self::assertSame(0, $ctx['http']->requestCount());
        self::assertSame([], $ctx['delays']->items);
        self::assertSame(1, $ctx['delivery']->count());
        self::assertTrue($ctx['delivery']->listFailed()[0]->terminal);

        $throwingPolicy = new class () implements WebhookUrlPolicyInterface {
            public function assertAllowed(string $url): void
            {
                throw new RuntimeException('policy failure');
            }

            public function isAllowed(string $url): bool
            {
                return false;
            }
        };
        $ctx2 = $this->dispatcher(
            store: (function (): InMemoryWebhookStore {
                $store = new InMemoryWebhookStore();
                $store->save($this->endpoint());

                return $store;
            })(),
            http: new FakeHttpClient($this->ok()),
            urlPolicy: $throwingPolicy,
        );
        $blocked = $ctx2['dispatcher']->dispatch('user.created', ['id' => 2])[0];
        self::assertFalse($blocked->success);
        self::assertStringContainsString('policy failure', $blocked->error ?? '');
        self::assertSame(0, $ctx2['http']->requestCount());
    }

    #[Test]
    public function readsResponseSnippetWithinLimitsAndClosesBody(): void
    {
        $stream = new CountingStream(str_repeat('x', 10000) . 'TAIL');
        $response = new Response(500, [], $stream);
        $ctx = $this->dispatcher(
            http: new FakeHttpClient($response),
            policy: $this->policy(['maxAttempts' => 1, 'maxResponseBytes' => 128, 'responseSnippetBytes' => 64]),
        );
        $ctx['store']->save($this->endpoint());

        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];

        self::assertFalse($result->success);
        self::assertSame(500, $result->statusCode);
        self::assertSame(str_repeat('x', 64), $result->responseSnippet);
        self::assertLessThanOrEqual(64, $stream->bytesRead);
        self::assertTrue($stream->isClosed());

        $streamZero = new CountingStream('should not be read');
        $ctxZero = $this->dispatcher(
            http: new FakeHttpClient(new Response(200, [], $streamZero)),
            policy: $this->policy(['maxAttempts' => 1, 'maxResponseBytes' => 128, 'responseSnippetBytes' => 0]),
        );
        $ctxZero['store']->save($this->endpoint());
        $zeroResult = $ctxZero['dispatcher']->dispatch('user.created', ['id' => 2])[0];
        self::assertTrue($zeroResult->success);
        self::assertNull($zeroResult->responseSnippet);
        self::assertSame(0, $streamZero->bytesRead);
        self::assertTrue($streamZero->isClosed());
    }

    #[Test]
    public function handlesEmptyResponseBodyAndValidationErrors(): void
    {
        $ctx = $this->dispatcher(http: new FakeHttpClient(new Response(204, [], '')));
        $ctx['store']->save($this->endpoint());
        $result = $ctx['dispatcher']->dispatch('user.created', ['id' => 1])[0];
        self::assertTrue($result->success);
        self::assertSame(204, $result->statusCode);
        self::assertNull($result->responseSnippet);

        try {
            $ctx['dispatcher']->dispatch('');
            self::fail('Expected invalid event exception');
        } catch (InvalidWebhookEndpointException) {
            $this->addToAssertionCount(1);
        }

        $resource = fopen('php://memory', 'r+');
        self::assertIsResource($resource);

        try {
            $ctx['dispatcher']->dispatch('user.created', ['bad' => $resource]);
            self::fail('Expected payload encoding failure');
        } catch (WebhookDeliveryException $error) {
            self::assertStringContainsString('encode', $error->getMessage());
        } finally {
            fclose($resource);
        }
    }

    #[Test]
    public function retryFailedAttemptsDueRecordsSchedulesNextAttemptAndDeletesOnSuccess(): void
    {
        $secret = new WebhookSecret(str_repeat('r', 32));
        $endpoint = $this->endpoint(secret: $secret);
        $store = new InMemoryWebhookStore();
        $store->save($endpoint);
        $http = new FakeHttpClient($this->ok('still failing', 503), $this->ok('fixed', 200));
        $ctx = $this->dispatcher(store: $store, http: $http);

        $payload = json_encode(
            ['id' => 'wh-retry', 'event' => 'user.created', 'created_at' => 1700000000, 'data' => ['id' => 9]],
            JSON_THROW_ON_ERROR,
        );
        $record = new WebhookDeliveryRecord(
            deliveryId: 'retry-1',
            webhookId: 'wh-retry',
            endpointId: 'ep-1',
            event: 'user.created',
            payload: $payload,
            attempts: 1,
            maxAttempts: 3,
            nextAttemptAt: 1700000010,
            lastStatusCode: 500,
            lastError: 'HTTP 500',
            terminal: false,
            createdAt: 1700000000,
            updatedAt: 1700000000,
            lastResponseSnippet: 'old',
        );
        $ctx['delivery']->save($record);

        $ctx['clock']->now = 1700000005;
        $initialRetry = $ctx['dispatcher']->retryFailed();
        self::assertSame([], $initialRetry);
        self::assertSame(0, $http->requestCount());

        $ctx['clock']->now = 1700000010;
        $results = $ctx['dispatcher']->retryFailed();
        self::assertCount(1, $results);
        $failed = $results[0];
        self::assertFalse($failed->success);
        self::assertSame(503, $failed->statusCode);
        self::assertSame(2, $failed->attempts);
        self::assertSame(3, $failed->maxAttempts);
        self::assertTrue($failed->retryable);
        self::assertFalse($failed->terminal);
        self::assertSame(1700000010 + 20, $failed->nextAttemptAt);
        self::assertSame(1, $http->requestCount());
        self::assertSame((string) $http->requests()[0]->getBody(), $payload);
        self::assertSame('1700000010', $http->requests()[0]->getHeaderLine('X-Webhook-Timestamp'));
        self::assertTrue((new WebhookSigner())->verify(
            $secret,
            'wh-retry',
            $payload,
            '1700000010',
            $http->requests()[0]->getHeaderLine('X-Webhook-Signature'),
            1700000010,
        ));

        $updated = $ctx['delivery']->find('retry-1');
        self::assertNotNull($updated);
        self::assertSame(2, $updated->attempts);
        self::assertSame(1700000030, $updated->nextAttemptAt);
        self::assertFalse($updated->terminal);
        self::assertSame([], $ctx['delivery']->listDue(1700000029));
        self::assertCount(1, $ctx['delivery']->listDue(1700000030));

        $ctx['clock']->now = 1700000030;
        $success = $ctx['dispatcher']->retryFailed();
        self::assertCount(1, $success);
        self::assertTrue($success[0]->success);
        self::assertSame(3, $success[0]->attempts);
        self::assertSame('fixed', $success[0]->responseSnippet);
        self::assertSame(2, $http->requestCount());
        self::assertSame(0, $ctx['delivery']->count());
        self::assertSame('1700000030', $http->requests()[1]->getHeaderLine('X-Webhook-Timestamp'));
    }

    #[Test]
    public function retryFailedMarksMissingDisabledAndExhaustedRecordsTerminal(): void
    {
        $store = new InMemoryWebhookStore();
        $disabled = $this->endpoint('ep-disabled', enabled: false);
        $store->save($disabled);
        $http = new FakeHttpClient();
        $ctx = $this->dispatcher(store: $store, http: $http);
        $payload = '{"id":"wh","event":"user.created","created_at":1,"data":{}}';

        $missing = new WebhookDeliveryRecord('d-missing', 'wh-missing', 'ep-missing', 'user.created', $payload, 1, 3, 100, 500, 'HTTP 500', false, 90, 90);
        $disabledRecord = new WebhookDeliveryRecord('d-disabled', 'wh-disabled', 'ep-disabled', 'user.created', $payload, 1, 3, 100, 500, 'HTTP 500', false, 90, 90);
        $exhausted = new WebhookDeliveryRecord('d-exhausted', 'wh-exhausted', 'ep-disabled', 'user.created', $payload, 3, 3, 100, 500, 'HTTP 500', false, 90, 90);
        $ctx['delivery']->save($missing);
        $ctx['delivery']->save($disabledRecord);
        $ctx['delivery']->save($exhausted);

        $results = $ctx['dispatcher']->retryFailed(100);

        self::assertCount(3, $results);
        self::assertSame(0, $http->requestCount());

        $missingUpdated = $ctx['delivery']->find('d-missing');
        self::assertNotNull($missingUpdated);
        self::assertTrue($missingUpdated->terminal);
        self::assertStringContainsString('no longer exists', $missingUpdated->lastError ?? '');

        $disabledUpdated = $ctx['delivery']->find('d-disabled');
        self::assertNotNull($disabledUpdated);
        self::assertTrue($disabledUpdated->terminal);
        self::assertStringContainsString('disabled', $disabledUpdated->lastError ?? '');

        $exhaustedUpdated = $ctx['delivery']->find('d-exhausted');
        self::assertNotNull($exhaustedUpdated);
        self::assertTrue($exhaustedUpdated->terminal);
        self::assertStringContainsString('disabled', $exhaustedUpdated->lastError ?? '');
        self::assertSame([], $ctx['dispatcher']->retryFailed(1000));
    }

    #[Test]
    public function enqueueAndQueueJobHandlerDeliverOnceAndContinueAttempts(): void
    {
        $secret = new WebhookSecret(str_repeat('q', 32));
        $endpoint = $this->endpoint(secret: $secret);
        $store = new InMemoryWebhookStore();
        $store->save($endpoint);
        $http = new FakeHttpClient(
            $this->ok('terminal failure', 400),
            $this->ok('ok', 200),
        );
        $policy = $this->policy(['maxAttempts' => 1]);
        $ctx = $this->dispatcher(store: $store, http: $http, policy: $policy);
        $queue = new InMemoryWebhookQueue(static fn (): int => 1700000000);

        $jobs = $ctx['dispatcher']->enqueue($queue, 'user.created', ['id' => 42], ['maxAttempts' => 1]);
        self::assertCount(1, $jobs);
        $job = $jobs[0];
        self::assertSame(1, $queue->count());
        self::assertSame($job->deliveryId, $queue->push($job, 5));
        self::assertSame(1, $queue->count());

        $popped = $queue->pop(1700000000);
        self::assertSame($job, $popped);
        self::assertNull($queue->pop(1700000000));

        $handler = new WebhookDeliveryJobHandler($ctx['dispatcher']);
        $result = $handler($job->toArray());
        self::assertFalse($result->success);
        self::assertSame(400, $result->statusCode);
        self::assertTrue($result->terminal);
        self::assertSame(1, $http->requestCount());
        self::assertSame(1, $ctx['delivery']->count());

        // Terminal record is idempotent: replaying the job does not re-send.
        $replay = $ctx['dispatcher']->deliverJob($job);
        self::assertFalse($replay->success);
        self::assertTrue($replay->terminal);
        self::assertSame(1, $http->requestCount());
        self::assertSame(1, $ctx['delivery']->count());

        // continue attempts on an existing non-terminal record
        $store2 = new InMemoryWebhookStore();
        $store2->save($this->endpoint(secret: $secret));
        $http2 = new FakeHttpClient($this->ok('success on second attempt', 200));
        $ctx2 = $this->dispatcher(store: $store2, http: $http2, policy: $this->policy(['maxAttempts' => 3]));
        $payload = '{"id":"wh-2","event":"user.created","created_at":1700000000,"data":{}}';
        $job2 = new WebhookDeliveryJob(
            deliveryId: 'job-2',
            webhookId: 'wh-2',
            endpointId: 'ep-1',
            event: 'user.created',
            payload: $payload,
            maxAttempts: 3,
            createdAt: 1700000000,
        );
        $ctx2['delivery']->save(new WebhookDeliveryRecord(
            'job-2',
            'wh-2',
            'ep-1',
            'user.created',
            $payload,
            1,
            3,
            1700000000,
            500,
            'HTTP 500',
            false,
            1700000000,
            1700000000,
        ));
        $second = $job2->handle($ctx2['dispatcher']);
        self::assertTrue($second->success);
        self::assertSame(2, $second->attempts);
        self::assertSame(1, $http2->requestCount());
        self::assertSame(0, $ctx2['delivery']->count());
        self::assertTrue((new WebhookSigner())->verify(
            $secret,
            'wh-2',
            $payload,
            '1700000000',
            $http2->lastRequest()?->getHeaderLine('X-Webhook-Signature') ?? '',
            1700000000,
        ));
    }

    #[Test]
    public function queuedJobForMissingOrDisabledEndpointBecomesTerminalAndJobSerializes(): void
    {
        $store = new InMemoryWebhookStore();
        $store->save($this->endpoint('ep-disabled', enabled: false));
        $http = new FakeHttpClient();
        $ctx = $this->dispatcher(store: $store, http: $http);

        $job = new WebhookDeliveryJob(
            deliveryId: 'job-missing',
            webhookId: 'wh-missing',
            endpointId: 'ep-missing',
            event: 'user.created',
            payload: '{"id":"wh-missing"}',
            maxAttempts: 2,
            createdAt: 1700000000,
        );
        self::assertSame($job->toArray(), WebhookDeliveryJob::fromArray($job->toArray())->toArray());

        $missingResult = $ctx['dispatcher']->deliverJob($job);
        self::assertFalse($missingResult->success);
        self::assertTrue($missingResult->terminal);
        self::assertStringContainsString('no longer exists', $missingResult->error ?? '');
        self::assertSame(0, $missingResult->attempts);
        $missingRecord = $ctx['delivery']->find('job-missing');
        self::assertNotNull($missingRecord);
        self::assertTrue($missingRecord->terminal);

        $disabledResult = WebhookDeliveryJob::fromArray([
            'delivery_id' => 'job-disabled',
            'webhook_id' => 'wh-disabled',
            'endpoint_id' => 'ep-disabled',
            'event' => 'user.created',
            'payload' => '{"id":"wh-disabled"}',
            'max_attempts' => 2,
            'created_at' => 1700000000,
        ])->handle($ctx['dispatcher']);
        self::assertFalse($disabledResult->success);
        self::assertTrue($disabledResult->terminal);
        self::assertStringContainsString('disabled', $disabledResult->error ?? '');
        self::assertSame(0, $http->requestCount());

        foreach ([
            ['delivery_id' => 1],
            ['max_attempts' => '2'],
            ['payload' => ''],
        ] as $override) {
            try {
                WebhookDeliveryJob::fromArray(array_merge($job->toArray(), $override));
                self::fail('Expected invalid job exception');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function inMemoryQueueRespectsDelayOrderAndValidation(): void
    {
        $now = 1000;
        $queue = new InMemoryWebhookQueue(static function () use (&$now): int {
            return $now;
        });
        $jobA = new WebhookDeliveryJob('a', 'w1', 'ep', 'user.created', '{}', 1, 1000);
        $jobB = new WebhookDeliveryJob('b', 'w2', 'ep', 'user.created', '{}', 1, 1000);
        $jobC = new WebhookDeliveryJob('c', 'w3', 'ep', 'user.created', '{}', 1, 1000);

        self::assertSame('a', $queue->push($jobA, 10));
        self::assertSame('b', $queue->push($jobB, 0));
        self::assertSame('c', $queue->push($jobC, 0));
        self::assertSame(3, $queue->count());
        self::assertSame(['a', 'b', 'c'], array_map(static fn (WebhookDeliveryJob $j): string => $j->deliveryId, $queue->jobs()));

        self::assertSame($jobB, $queue->pop(1000));
        self::assertSame($jobC, $queue->pop(1000));
        self::assertNull($queue->pop(1009));
        self::assertSame($jobA, $queue->pop(1010));
        self::assertNull($queue->pop(1010));
        self::assertSame(0, $queue->count());

        $queue->push($jobB);
        $queue->clear();
        self::assertSame(0, $queue->count());

        $this->expectException(InvalidArgumentException::class);
        $queue->push($jobA, -1);
    }

    #[Test]
    public function eventBridgeDispatchesNamePayloadAndPublicPropertyEvents(): void
    {
        $ctx = $this->dispatcher(http: new FakeHttpClient($this->ok(), $this->ok(), $this->ok()));
        $ctx['store']->save($this->endpoint(events: ['*']));
        $bridge = new WebhookEventBridge($ctx['dispatcher']);

        $results = $bridge(new class () {
            public function name(): string
            {
                return 'user.created';
            }

            /**
             * @return array<string, mixed>
             */
            public function payload(): array
            {
                return ['id' => 11];
            }
        });
        self::assertCount(1, $results);
        self::assertSame('user.created', $this->decoded($ctx['http']->requests()[0])['event']);
        self::assertSame(['id' => 11], $this->decoded($ctx['http']->requests()[0])['data']);

        $plain = new PlainTestEvent();
        $plainResult = $bridge($plain);
        self::assertTrue($plainResult[0]->success);
        $plainDecoded = $this->decoded($ctx['http']->requests()[1]);
        self::assertSame(PlainTestEvent::class, $plainDecoded['event']);
        self::assertSame(['title' => 'hello'], $plainDecoded['data']);

        $custom = new WebhookEventBridge($ctx['dispatcher'], static fn (object $event): array => ['order.paid', ['id' => 3]]);
        $customResults = $custom->dispatchForEvent('order.paid', ['id' => 4]);
        self::assertTrue($customResults[0]->success);
        self::assertSame('order.paid', $this->decoded($ctx['http']->requests()[2])['event']);
        self::assertSame(['id' => 4], $this->decoded($ctx['http']->requests()[2])['data']);

        $badExtractor = new WebhookEventBridge($ctx['dispatcher'], static fn (object $event): string => 'nope');
        try {
            $badExtractor($plain);
            self::fail('Expected extractor validation error');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $badName = new WebhookEventBridge($ctx['dispatcher']);
        try {
            $badName(new class () {
                public function name(): string
                {
                    return '';
                }
            });
            self::fail('Expected invalid event name error');
        } catch (\Renesans\Webhooks\Exception\WebhookException) {
            $this->addToAssertionCount(1);
        }

        $badPayload = new WebhookEventBridge($ctx['dispatcher']);
        try {
            $badPayload(new class () {
                public function name(): string
                {
                    return 'user.created';
                }

                public function payload(): string
                {
                    return 'nope';
                }
            });
            self::fail('Expected invalid payload error');
        } catch (\Renesans\Webhooks\Exception\WebhookException) {
            $this->addToAssertionCount(1);
        }

        $numericKeys = new WebhookEventBridge($ctx['dispatcher'], static fn (object $event): array => ['user.created', [1, 2]]);
        try {
            $numericKeys($plain);
            self::fail('Expected numeric payload keys error');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}

final class PlainTestEvent
{
    public string $title = 'hello';
}
