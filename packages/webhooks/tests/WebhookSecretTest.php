<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Webhooks\Exception\InvalidWebhookSecretException;
use Renesans\Webhooks\WebhookSecret;

final class WebhookSecretTest extends TestCase
{
    #[Test]
    public function generatesUrlSafeSecretsOfAtLeast32Bytes(): void
    {
        $first = WebhookSecret::generate();
        $second = WebhookSecret::generate();

        self::assertGreaterThanOrEqual(WebhookSecret::MIN_LENGTH, strlen($first->reveal()));
        self::assertSame(43, strlen($first->reveal()));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $first->reveal());
        self::assertNotSame($first->reveal(), $second->reveal());
        self::assertTrue($first->equals($first));
        self::assertFalse($first->equals($second));
    }

    #[Test]
    public function rejectsShortOrControlContainingSecrets(): void
    {
        foreach (['', 'short', str_repeat('a', 31), str_repeat('a', 32) . ' ', "abc\n" . str_repeat('a', 40), str_repeat('a', 32) . "\0"] as $value) {
            try {
                new WebhookSecret($value);
                self::fail('Expected InvalidWebhookSecretException for secret');
            } catch (InvalidWebhookSecretException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame(str_repeat('a', 32), (new WebhookSecret(str_repeat('a', 32)))->reveal());
    }

    #[Test]
    public function redactsSecretInDebugInfoAndDisplay(): void
    {
        $secret = new WebhookSecret('super-secret-value-that-is-long-enough-123456');
        $debug = $secret->__debugInfo();

        self::assertStringStartsWith('***', $secret->redacted());
        self::assertStringNotContainsString('super-secret', $debug['value']);
        self::assertStringEndsWith('3456', $secret->redacted());
        self::assertStringNotContainsString('super-secret', print_r($secret, true));
    }

    #[Test]
    public function fromMixedAcceptsInstancesAndStrings(): void
    {
        $value = str_repeat('s', 32);
        $secret = WebhookSecret::fromMixed($value);

        self::assertSame($value, $secret->reveal());
        self::assertSame($secret, WebhookSecret::fromMixed($secret));

        $this->expectException(InvalidWebhookSecretException::class);
        WebhookSecret::fromMixed(123);
    }
}
