<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\Response;
use Renesans\Webhooks\InMemoryWebhookDeliveryStore;
use Renesans\Webhooks\InMemoryWebhookStore;
use Renesans\Webhooks\JsonFileWebhookDeliveryStore;
use Renesans\Webhooks\SafeWebhookHttpClientInterface;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\WebhookAddressFilteringHttpClientInterface;
use Renesans\Webhooks\WebhookConsumerVerifier;
use Renesans\Webhooks\WebhookDeliveryJob;
use Renesans\Webhooks\WebhookDeliveryPolicy;
use Renesans\Webhooks\WebhookDeliveryRecord;
use Renesans\Webhooks\WebhookDispatcher;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookSecret;
use Renesans\Webhooks\WebhookSigner;
use Renesans\Webhooks\WebhookUrlPolicyInterface;
use RuntimeException;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class HardeningTest extends TestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    private function runLoop(float $timeoutSeconds = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$this->loop->isIdle()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Event loop did not become idle in time');
            }

            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, \min(20_000_000, $deadline - $now))));
        }
    }

    private function endpoint(): WebhookEndpoint
    {
        return new WebhookEndpoint(
            id: 'ep-1',
            url: 'https://hooks.example.com/ep-1',
            secret: new WebhookSecret(str_repeat('s', 32)),
            events: ['user.*'],
        );
    }

    #[Test]
    public function consumerVerifierFailsClosedWithoutExplicitReplayStore(): void
    {
        $secret = WebhookSecret::generate();
        $signer = new WebhookSigner();

        foreach ([
            static fn () => new WebhookConsumerVerifier($secret, $signer, 300),
            static fn () => new WebhookConsumerVerifier(
                $secret,
                $signer,
                300,
                replayStore: new \Renesans\Webhooks\InMemoryWebhookReplayStore(),
            ),
        ] as $construct) {
            try {
                $construct();
                self::fail('Expected replay-store configuration failure');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('replay', strtolower($error->getMessage()));
            }
        }

        $timestamp = 1700000000;
        $body = '{"id":"evt_default_replay","event":"user.created"}';
        $headers = [
            'X-Webhook-Id' => 'evt_default_replay',
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => $signer->sign($secret, 'evt_default_replay', $body, $timestamp),
        ];
        $verifier = new WebhookConsumerVerifier(
            $secret,
            $signer,
            300,
            static fn (): int => $timestamp,
            allowInMemoryReplayStore: true,
        );

        self::assertTrue($verifier->verify($body, $headers));
        self::assertFalse($verifier->verify($body, $headers));
    }

    #[Test]
    public function consumerVerifierWithPersistentReplayStoreRejectsReplaysAcrossInstances(): void
    {
        $secret = WebhookSecret::generate();
        $signer = new WebhookSigner();
        $timestamp = 1700000000;
        $body = '{"id":"evt_persistent_replay","event":"user.created"}';
        $headers = [
            'X-Webhook-Id' => 'evt_persistent_replay',
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => $signer->sign($secret, 'evt_persistent_replay', $body, $timestamp),
        ];
        $directory = sys_get_temp_dir() . '/renesans-webhooks-replay-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700, true);
        $path = $directory . '/replay.json';

        try {
            $first = new WebhookConsumerVerifier(
                $secret,
                $signer,
                300,
                static fn (): int => $timestamp,
                replayStore: new \Renesans\Webhooks\JsonFileWebhookReplayStore($path),
            );
            $second = new WebhookConsumerVerifier(
                $secret,
                $signer,
                300,
                static fn (): int => $timestamp,
                replayStore: new \Renesans\Webhooks\JsonFileWebhookReplayStore($path),
            );

            self::assertTrue($first->verify($body, $headers));
            self::assertFalse($second->verify($body, $headers));

            $freshBody = '{"id":"evt_fresh_replay","event":"user.created"}';
            $freshHeaders = [
                'X-Webhook-Id' => 'evt_fresh_replay',
                'X-Webhook-Timestamp' => (string) $timestamp,
                'X-Webhook-Signature' => $signer->sign($secret, 'evt_fresh_replay', $freshBody, $timestamp),
            ];
            self::assertTrue($second->verify($freshBody, $freshHeaders));
            self::assertFalse($first->verify($freshBody, $freshHeaders));
        } finally {
            foreach (\glob($directory . '/*') ?: [] as $file) {
                @\unlink($file);
            }
            @\rmdir($directory);
        }
    }

    #[Test]
    public function customSafeClientIsRejectedWhenDnsResolutionIsDisabled(): void
    {
        $client = new class () implements SafeWebhookHttpClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'ok');
            }
        };

        try {
            new WebhookDispatcher(
                new InMemoryWebhookStore(),
                new InMemoryWebhookDeliveryStore(),
                $client,
                urlPolicy: new SafeWebhookUrlPolicy(resolveDns: false),
            );
            self::fail('Expected fail-closed rejection for custom client without DNS policy');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('DNS', $exception->getMessage());
        }

        $allowed = new WebhookDispatcher(
            new InMemoryWebhookStore(),
            new InMemoryWebhookDeliveryStore(),
            $client,
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
        );
        self::assertInstanceOf(WebhookDispatcher::class, $allowed);
    }

    #[Test]
    public function addressFilteringClientReceivesPolicyFilter(): void
    {
        $client = new class () implements WebhookAddressFilteringHttpClientInterface {
            /** @var (callable(string): bool)|null */
            public $filter = null;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'ok');
            }

            public function withAddressFilter(callable $filter): ClientInterface
            {
                $clone = clone $this;
                $clone->filter = $filter;

                return $clone;
            }
        };

        $dispatcher = new WebhookDispatcher(
            new InMemoryWebhookStore(),
            new InMemoryWebhookDeliveryStore(),
            $client,
            urlPolicy: new SafeWebhookUrlPolicy(resolveDns: false),
        );
        $transport = (new \ReflectionProperty($dispatcher, 'httpClient'))->getValue($dispatcher);
        $effective = $transport->getEffectiveClient();
        self::assertSame($client::class, $effective::class);
        $filter = (new \ReflectionProperty($effective, 'filter'))->getValue($effective);
        self::assertIsCallable($filter);
        self::assertFalse($filter('127.0.0.1'));
        self::assertTrue($filter('93.184.216.34'));
    }

    #[Test]
    public function deliverJobClaimsDeliveryAtomicallyUnderConcurrency(): void
    {
        $store = new InMemoryWebhookStore();
        $store->save($this->endpoint());
        $deliveryStore = new InMemoryWebhookDeliveryStore();
        $http = new class () implements SafeWebhookHttpClientInterface {
            public int $calls = 0;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls++;
                delay(0.05);

                return new Response(200, [], 'ok');
            }
        };
        $clock = static fn (): int => 1700000000;
        $dispatcher = new WebhookDispatcher(
            $store,
            $deliveryStore,
            $http,
            policy: new WebhookDeliveryPolicy(maxAttempts: 3),
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: $clock,
        );
        $job = new WebhookDeliveryJob(
            deliveryId: 'job-race',
            webhookId: 'wh-race',
            endpointId: 'ep-1',
            event: 'user.created',
            payload: '{"id":"wh-race"}',
            maxAttempts: 3,
            createdAt: 1700000000,
        );
        $results = [];

        async(static function () use ($dispatcher, $job, &$results): void {
            $results[] = $dispatcher->deliverJob($job);
        });
        async(static function () use ($dispatcher, $job, &$results): void {
            $results[] = $dispatcher->deliverJob($job);
        });

        $this->runLoop();

        self::assertSame(1, $http->calls);
        self::assertCount(2, $results);
        self::assertSame(1, \count(\array_filter($results, static fn ($result): bool => $result->success)));
        self::assertSame(1, \count(\array_filter($results, static fn ($result): bool => !$result->success && $result->retryable)));
    }

    #[Test]
    public function retryFailedClaimsDueRecordsAtomicallyUnderConcurrency(): void
    {
        $store = new InMemoryWebhookStore();
        $store->save($this->endpoint());
        $deliveryStore = new InMemoryWebhookDeliveryStore();
        $deliveryStore->save(new WebhookDeliveryRecord(
            deliveryId: 'retry-race',
            webhookId: 'wh-retry',
            endpointId: 'ep-1',
            event: 'user.created',
            payload: '{"id":"wh-retry"}',
            attempts: 1,
            maxAttempts: 3,
            nextAttemptAt: 100,
            lastStatusCode: 500,
            lastError: 'HTTP 500',
            terminal: false,
            createdAt: 90,
            updatedAt: 90,
        ));
        $http = new class () implements SafeWebhookHttpClientInterface {
            public int $calls = 0;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls++;
                delay(0.05);

                return new Response(200, [], 'ok');
            }
        };
        $dispatcher = new WebhookDispatcher(
            $store,
            $deliveryStore,
            $http,
            policy: new WebhookDeliveryPolicy(maxAttempts: 3),
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: static fn (): int => 100,
        );
        $results = [];

        async(static function () use ($dispatcher, &$results): void {
            $results = \array_merge($results, $dispatcher->retryFailed());
        });
        async(static function () use ($dispatcher, &$results): void {
            $results = \array_merge($results, $dispatcher->retryFailed());
        });

        $this->runLoop();

        self::assertSame(1, $http->calls);
        self::assertCount(1, $results);
        self::assertTrue($results[0]->success);
    }

    #[Test]
    public function jsonDeliveryStoreClaimsAtomically(): void
    {
        $path = \sys_get_temp_dir() . '/renesans-webhooks-claim-' . \bin2hex(\random_bytes(6)) . '/deliveries.json';
        $store = new JsonFileWebhookDeliveryStore($path);
        $record = new WebhookDeliveryRecord(
            deliveryId: 'claim-1',
            webhookId: 'wh-1',
            endpointId: 'ep-1',
            event: 'user.created',
            payload: '{"id":"wh-1"}',
            attempts: 1,
            maxAttempts: 3,
            nextAttemptAt: 100,
            lastStatusCode: 500,
            lastError: 'HTTP 500',
            terminal: false,
            createdAt: 90,
            updatedAt: 90,
        );

        try {
            $store->save($record);
            $first = $store->claim('claim-1', null, 100, 400);
            self::assertNotNull($first);
            self::assertSame(400, $first->nextAttemptAt);
            self::assertNull($store->claim('claim-1', null, 100, 400));
            self::assertNull($store->claim('claim-1', null, 250, 550));

            $recovered = $store->claim('claim-1', null, 400, 700);
            self::assertNotNull($recovered);
            self::assertSame(700, $recovered->nextAttemptAt);

            $new = $store->claim('claim-new', new WebhookDeliveryRecord(
                deliveryId: 'claim-new',
                webhookId: 'wh-2',
                endpointId: 'ep-1',
                event: 'user.created',
                payload: '{"id":"wh-2"}',
                attempts: 0,
                maxAttempts: 2,
                nextAttemptAt: 0,
                lastStatusCode: null,
                lastError: null,
                terminal: false,
                createdAt: 100,
                updatedAt: 100,
            ), 400, 700);
            self::assertNotNull($new);
            self::assertSame(700, $new->nextAttemptAt);
            self::assertTrue($store->deleteFailed('claim-1'));
            self::assertTrue($store->deleteFailed('claim-new'));
            $terminal = $record->withAttempt(3, 0, 500, 'exhausted', true, 100);
            $store->save($terminal);
            self::assertNull($store->claim('claim-1', null, 1000, 1300));
        } finally {
            $dir = \dirname($path);
            foreach (\glob($dir . '/*') ?: [] as $file) {
                @\unlink($file);
            }
            @\rmdir($dir);
        }
    }
}
