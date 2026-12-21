<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;
use Renesans\Webhooks\WebhookEventMatcher;

final class WebhookEventMatcherTest extends TestCase
{
    #[Test]
    public function matchesExactAndWildcardPatterns(): void
    {
        self::assertTrue(WebhookEventMatcher::matches('user.created', 'user.created'));
        self::assertFalse(WebhookEventMatcher::matches('user.created', 'user.deleted'));
        self::assertTrue(WebhookEventMatcher::matches('user.*', 'user.created'));
        self::assertTrue(WebhookEventMatcher::matches('user.*', 'user.profile.updated'));
        self::assertFalse(WebhookEventMatcher::matches('user.*', 'order.created'));
        self::assertTrue(WebhookEventMatcher::matches('*', 'anything.happened'));
        self::assertTrue(WebhookEventMatcher::matches('*.paid', 'order.paid'));
        self::assertTrue(WebhookEventMatcher::matches('order.pay*', 'order.payment.settled'));
        self::assertTrue(WebhookEventMatcher::matches('App\\Events\\*', 'App\\Events\\UserCreated'));
        self::assertFalse(WebhookEventMatcher::matches('user.created', 'user.created '));
        self::assertFalse(WebhookEventMatcher::matches('user.*', ''));
    }

    #[Test]
    public function matchesAnyHandlesList(): void
    {
        self::assertTrue(WebhookEventMatcher::matchesAny(['order.*', 'invoice.paid'], 'invoice.paid'));
        self::assertFalse(WebhookEventMatcher::matchesAny(['order.*', 'invoice.paid'], 'user.created'));
        self::assertFalse(WebhookEventMatcher::matchesAny([], 'user.created'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPatterns(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['user created'];
        yield 'double star' => ['user.**'];
        yield 'empty segment' => ['user..created'];
        yield 'leading dot' => ['.user.created'];
        yield 'trailing dot' => ['user.created.'];
        yield 'slash' => ['user/created'];
        yield 'too long' => [str_repeat('a', 192)];
    }

    #[Test]
    #[DataProvider('invalidPatterns')]
    public function rejectsInvalidPatterns(string $pattern): void
    {
        $this->expectException(InvalidWebhookEndpointException::class);
        WebhookEventMatcher::assertValidPattern($pattern);
    }

    #[Test]
    public function rejectsInvalidEventNames(): void
    {
        foreach (['', 'user created', "user.created\n", str_repeat('a', 192), 'user.*'] as $event) {
            try {
                WebhookEventMatcher::assertValidEventName($event);
                self::fail('Expected invalid event name exception');
            } catch (InvalidWebhookEndpointException) {
                $this->addToAssertionCount(1);
            }
        }

        WebhookEventMatcher::assertValidEventName('user.created');
    }
}
