<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookSecret;

final class WebhookEndpointTest extends TestCase
{
    #[Test]
    public function normalizesUrl(): void
    {
        $secret = WebhookSecret::generate();
        $endpoint = new WebhookEndpoint(
            id: 'ep-1',
            url: 'HTTPS://Example.COM:443/Hooks/Receive?x=1',
            secret: $secret,
            events: ['user.*'],
        );

        self::assertSame('https://example.com/Hooks/Receive?x=1', $endpoint->url);
        self::assertSame('https://example.com:8443/hook', (new WebhookEndpoint('ep-2', 'https://example.com:8443/hook', $secret, ['a.b']))->url);
        self::assertSame('http://example.com/', (new WebhookEndpoint('ep-3', 'HTTP://EXAMPLE.com:80', $secret, ['a.b']))->url);
        self::assertSame('http://[::1]:8080/hook', (new WebhookEndpoint('ep-6', 'http://[::1]:8080/hook', $secret, ['a.b']))->url);
        self::assertSame('https://93.184.216.34/hook', (new WebhookEndpoint('ep-4', 'https://93.184.216.34/hook', $secret, ['a.b']))->url);
        self::assertSame('https://example.com/hook', (new WebhookEndpoint('ep-5', 'https://example.com./hook', $secret, ['a.b']))->url);
    }

    #[Test]
    public function rejectsUnsafeUrls(): void
    {
        $secret = WebhookSecret::generate();

        $urls = [
            '',
            'ftp://example.com/hook',
            'file:///etc/passwd',
            'http://user:pass@example.com/hook',
            'http://user@example.com/hook',
            'http://example.com/hook#fragment',
            'http://example.com/hook with space',
            "http://example.com/hook\n",
            'http://example.com\\@evil.com/hook',
            'http:///hook',
            'http://localhost:0/hook',
            'http://exa_mple.com/hook',
            'http://example.com:99999/hook',
            '//example.com/hook',
        ];

        foreach ($urls as $url) {
            try {
                new WebhookEndpoint('ep', $url, $secret, ['a.b']);
                self::fail('Expected invalid URL for ' . $url);
            } catch (InvalidWebhookEndpointException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function validatesEventsHeadersAndDescription(): void
    {
        $secret = WebhookSecret::generate();

        $endpoint = new WebhookEndpoint(
            id: 'ep-1',
            url: 'https://example.com/hook',
            secret: $secret,
            events: ['user.created', 'order.*'],
            headers: ['X-Custom' => ' value '],
            description: 'Primary hook',
            createdAt: 100,
            updatedAt: 200,
        );

        self::assertSame(['X-Custom' => 'value'], $endpoint->headers);
        self::assertTrue($endpoint->enabled);
        self::assertTrue($endpoint->isEnabled());
        self::assertTrue($endpoint->matchesEvent('order.paid'));
        self::assertFalse($endpoint->matchesEvent('invoice.paid'));

        $invalid = [
            ['events' => []],
            ['events' => ['user.created', 'user.created']],
            ['events' => ['bad pattern']],
            ['events' => [123]],
            ['headers' => ['Host' => 'evil.test']],
            ['headers' => ['Content-Type' => 'text/plain']],
            ['headers' => ['X-Webhook-Signature' => 'v1=deadbeef']],
            ['headers' => ['X-Bad' => "line\r\nInjected: yes"]],
            ['headers' => ['X-Dup' => 'a', 'x-dup' => 'b']],
            ['headers' => ['Bad Header' => 'value']],
            ['headers' => ['X-Number' => 123]],
            ['headers' => ['X-Long' => str_repeat('a', 4097)]],
            ['description' => "line\nbreak"],
            ['description' => str_repeat('a', 1025)],
            ['createdAt' => -1],
            ['updatedAt' => -1],
            ['id' => ''],
            ['id' => 'has space'],
        ];

        $reflection = new \ReflectionClass(WebhookEndpoint::class);

        foreach ($invalid as $overrides) {
            try {
                $reflection->newInstanceArgs([
                    'id' => $overrides['id'] ?? 'ep-1',
                    'url' => 'https://example.com/hook',
                    'secret' => $secret,
                    'events' => $overrides['events'] ?? ['user.created'],
                    'headers' => $overrides['headers'] ?? [],
                    'description' => $overrides['description'] ?? null,
                    'createdAt' => $overrides['createdAt'] ?? 0,
                    'updatedAt' => $overrides['updatedAt'] ?? 0,
                ]);
                self::fail('Expected invalid endpoint for ' . json_encode($overrides));
            } catch (InvalidWebhookEndpointException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function immutableWithersUpdateFieldsAndTimestamps(): void
    {
        $secret = WebhookSecret::generate();
        $endpoint = new WebhookEndpoint('ep-1', 'https://example.com/hook', $secret, ['user.*'], createdAt: 10, updatedAt: 10);

        $disabled = $endpoint->withEnabled(false, 20);
        self::assertFalse($disabled->enabled);
        self::assertSame(20, $disabled->updatedAt);
        self::assertTrue($endpoint->enabled);
        self::assertSame(10, $endpoint->updatedAt);

        $rotatedSecret = WebhookSecret::generate();
        $rotated = $endpoint->withSecret($rotatedSecret, 30);
        self::assertSame($rotatedSecret, $rotated->secret);
        self::assertSame($secret, $endpoint->secret);

        $events = $endpoint->withEvents(['order.*'], 40);
        self::assertSame(['order.*'], $events->events);
        self::assertSame(40, $events->updatedAt);

        $headers = $endpoint->withHeaders(['X-Trace' => '1'], 50);
        self::assertSame(['X-Trace' => '1'], $headers->headers);

        $url = $endpoint->withUrl('https://new.example.com/hook', 60);
        self::assertSame('https://new.example.com/hook', $url->url);

        $description = $endpoint->withDescription('desc', 70);
        self::assertSame('desc', $description->description);
        self::assertSame(10, $endpoint->updatedAt);
    }

    #[Test]
    public function serializesWithoutSecretUnlessRequestedAndRoundTrips(): void
    {
        $secret = WebhookSecret::generate();
        $endpoint = new WebhookEndpoint(
            id: 'ep-1',
            url: 'https://example.com/hook',
            secret: $secret,
            events: ['user.*'],
            headers: ['X-Custom' => '1'],
            description: 'desc',
            createdAt: 10,
            updatedAt: 20,
        );

        $public = $endpoint->toArray();
        self::assertSame($secret->redacted(), $public['secret']);
        self::assertStringNotContainsString($secret->reveal(), json_encode($public) ?: '');

        $stored = $endpoint->toArray(true);
        self::assertSame($secret->reveal(), $stored['secret']);

        $restored = WebhookEndpoint::fromArray($stored);
        self::assertSame($endpoint->id, $restored->id);
        self::assertSame($endpoint->url, $restored->url);
        self::assertSame($secret->reveal(), $restored->secret->reveal());
        self::assertSame($endpoint->events, $restored->events);
        self::assertSame($endpoint->headers, $restored->headers);
        self::assertSame($endpoint->description, $restored->description);
        self::assertSame(10, $restored->createdAt);
        self::assertSame(20, $restored->updatedAt);
        self::assertTrue($restored->enabled);
    }

    #[Test]
    public function rejectsMalformedFromArray(): void
    {
        $valid = [
            'id' => 'ep-1',
            'url' => 'https://example.com/hook',
            'secret' => str_repeat('s', 32),
            'events' => ['user.*'],
        ];

        $cases = [
            ['id' => 123],
            ['url' => 123],
            ['secret' => null],
            ['events' => 'user.*'],
            ['events' => [123]],
            ['enabled' => 'yes'],
            ['headers' => 'nope'],
            ['headers' => ['X' => 1]],
            ['description' => 5],
            ['created_at' => 'now'],
        ];

        foreach ($cases as $override) {
            try {
                WebhookEndpoint::fromArray(array_merge($valid, $override));
                self::fail('Expected invalid endpoint from array');
            } catch (\Renesans\Webhooks\Exception\WebhookException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
