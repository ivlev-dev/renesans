<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Webhooks\WebhookDeliveryPolicy;

final class WebhookDeliveryPolicyTest extends TestCase
{
    #[Test]
    public function exposesSafeDefaults(): void
    {
        $policy = new WebhookDeliveryPolicy();

        self::assertSame(4, $policy->maxAttempts);
        self::assertSame(5, $policy->baseDelaySeconds);
        self::assertSame(3600, $policy->maxDelaySeconds);
        self::assertSame(2.0, $policy->multiplier);
        self::assertSame(0.2, $policy->jitterRatio);
        self::assertSame(10.0, $policy->timeoutSeconds);
        self::assertSame(65536, $policy->maxResponseBytes);
        self::assertSame(512, $policy->responseSnippetBytes);
        self::assertTrue($policy->disableEndpointOnGone);
        self::assertSame('Renesans Webhooks/0.1', $policy->userAgent);
    }

    #[Test]
    public function computesExponentialBackoffWithDeterministicJitter(): void
    {
        $policy = new WebhookDeliveryPolicy(
            baseDelaySeconds: 10,
            maxDelaySeconds: 100,
            multiplier: 2.0,
            jitterRatio: 0.2,
        );

        self::assertSame(10, $policy->delayForAttempt(1, static fn (): float => 0.5));
        self::assertSame(20, $policy->delayForAttempt(2, static fn (): float => 0.5));
        self::assertSame(40, $policy->delayForAttempt(3, static fn (): float => 0.5));
        self::assertSame(80, $policy->delayForAttempt(4, static fn (): float => 0.5));
        self::assertSame(100, $policy->delayForAttempt(5, static fn (): float => 0.5));

        self::assertSame(8, $policy->delayForAttempt(1, static fn (): float => 0.0)); // 10 * 0.8
        self::assertSame(12, $policy->delayForAttempt(1, static fn (): float => 1.0)); // 10 * 1.2
        self::assertSame(100, $policy->delayForAttempt(5, static fn (): float => 1.0)); // capped
        self::assertSame(100, $policy->delayForAttempt(10, static fn (): float => 0.5));

        $noJitter = new WebhookDeliveryPolicy(baseDelaySeconds: 7, jitterRatio: 0.0, maxDelaySeconds: 1000);
        self::assertSame(7, $noJitter->delayForAttempt(1));
        self::assertSame(14, $noJitter->delayForAttempt(2));

        $zeroBase = new WebhookDeliveryPolicy(baseDelaySeconds: 0, maxDelaySeconds: 0);
        self::assertSame(0, $zeroBase->delayForAttempt(1));
    }

    #[Test]
    public function jitterSamplerIsClampedAndRandomDefaultIsInRange(): void
    {
        $policy = new WebhookDeliveryPolicy(baseDelaySeconds: 100, maxDelaySeconds: 1000, jitterRatio: 0.5);
        self::assertSame(50, $policy->delayForAttempt(1, static fn (): float => -5.0));
        self::assertSame(150, $policy->delayForAttempt(1, static fn (): float => 5.0));

        $delay = $policy->delayForAttempt(1);
        self::assertGreaterThanOrEqual(50, $delay);
        self::assertLessThanOrEqual(150, $delay);
    }

    #[Test]
    public function parsesConfigArrayIncludingNumericStrings(): void
    {
        $policy = WebhookDeliveryPolicy::fromArray([
            'max_attempts' => '5',
            'base_delay_seconds' => '2',
            'max_delay_seconds' => 60,
            'multiplier' => '3',
            'jitter_ratio' => '0.1',
            'timeout_seconds' => '4.5',
            'max_response_bytes' => 2048,
            'response_snippet_bytes' => 128,
            'disable_endpoint_on_gone' => false,
            'user_agent' => 'Custom/1.0',
        ]);

        self::assertSame(5, $policy->maxAttempts);
        self::assertSame(2, $policy->baseDelaySeconds);
        self::assertSame(60, $policy->maxDelaySeconds);
        self::assertSame(3.0, $policy->multiplier);
        self::assertSame(0.1, $policy->jitterRatio);
        self::assertSame(4.5, $policy->timeoutSeconds);
        self::assertSame(2048, $policy->maxResponseBytes);
        self::assertSame(128, $policy->responseSnippetBytes);
        self::assertFalse($policy->disableEndpointOnGone);
        self::assertSame('Custom/1.0', $policy->userAgent);
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $factories = [
            static fn () => new WebhookDeliveryPolicy(maxAttempts: 0),
            static fn () => new WebhookDeliveryPolicy(maxAttempts: 21),
            static fn () => new WebhookDeliveryPolicy(baseDelaySeconds: -1),
            static fn () => new WebhookDeliveryPolicy(baseDelaySeconds: 10, maxDelaySeconds: 5),
            static fn () => new WebhookDeliveryPolicy(maxDelaySeconds: 700000),
            static fn () => new WebhookDeliveryPolicy(multiplier: 0.5),
            static fn () => new WebhookDeliveryPolicy(multiplier: NAN),
            static fn () => new WebhookDeliveryPolicy(jitterRatio: 1.5),
            static fn () => new WebhookDeliveryPolicy(timeoutSeconds: 0.0),
            static fn () => new WebhookDeliveryPolicy(timeoutSeconds: INF),
            static fn () => new WebhookDeliveryPolicy(maxResponseBytes: 0),
            static fn () => new WebhookDeliveryPolicy(maxResponseBytes: 10, responseSnippetBytes: 11),
            static fn () => new WebhookDeliveryPolicy(responseSnippetBytes: -1),
            static fn () => new WebhookDeliveryPolicy(userAgent: ''),
            static fn () => new WebhookDeliveryPolicy(userAgent: "bad\r\nagent"),
            static fn () => WebhookDeliveryPolicy::fromArray(['max_attempts' => 'abc']),
            static fn () => WebhookDeliveryPolicy::fromArray(['jitter_ratio' => 'abc']),
            static fn () => WebhookDeliveryPolicy::fromArray(['disable_endpoint_on_gone' => 'yes']),
            static fn () => WebhookDeliveryPolicy::fromArray(['user_agent' => 123]),
            static fn () => (new WebhookDeliveryPolicy())->delayForAttempt(0),
            static fn () => (new WebhookDeliveryPolicy())->delayForAttempt(1, static fn (): string => 'bad'),
        ];

        foreach ($factories as $index => $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException for case ' . $index);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
