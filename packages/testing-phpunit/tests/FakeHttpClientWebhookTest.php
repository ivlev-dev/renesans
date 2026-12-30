<?php

declare(strict_types=1);

namespace Renesans\Testing\PhpUnit\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Testing\PhpUnit\FakeHttpClient;
use Renesans\Webhooks\InMemoryWebhookDeliveryStore;
use Renesans\Webhooks\InMemoryWebhookStore;
use Renesans\Webhooks\SafeWebhookHttpClientInterface;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\WebhookDispatcher;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookSecret;

final class FakeHttpClientWebhookTest extends TestCase
{
    #[Test]
    public function fakeHttpClientWorksWithWebhookDispatcherAsSafeClient(): void
    {
        $client = new FakeHttpClient();
        $client->on('POST', 'https://hooks.example.com/ep-1', new Response(200, [], 'accepted'));
        self::assertInstanceOf(SafeWebhookHttpClientInterface::class, $client);

        $store = new InMemoryWebhookStore();
        $store->save(new WebhookEndpoint(
            id: 'ep-1',
            url: 'https://hooks.example.com/ep-1',
            secret: new WebhookSecret(str_repeat('s', 32)),
            events: ['user.created'],
        ));
        $dispatcher = new WebhookDispatcher(
            store: $store,
            deliveryStore: new InMemoryWebhookDeliveryStore(),
            httpClient: $client,
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: static fn (): int => 1700000000,
        );

        $results = $dispatcher->dispatch('user.created', ['id' => 1]);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->success);
        self::assertSame(1, $client->requestCount());
        self::assertSame('accepted', $results[0]->responseSnippet);
    }
}
