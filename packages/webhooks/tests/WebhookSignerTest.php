<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Webhooks\WebhookConsumerVerifier;
use Renesans\Webhooks\Exception\InvalidWebhookSignatureException;
use Renesans\Webhooks\WebhookSecret;
use Renesans\Webhooks\WebhookSigner;

final class WebhookSignerTest extends TestCase
{
    #[Test]
    public function signsCanonicalIdDotTimestampDotPayloadWithHmacSha256(): void
    {
        $secret = new WebhookSecret('0123456789abcdef0123456789abcdef');
        $signer = new WebhookSigner();
        $payload = '{"id":"evt_1","event":"user.created","created_at":1700000000,"data":{"id":7}}';
        $id = 'evt_1';
        $timestamp = 1700000000;

        $expected = 'v1=' . hash_hmac('sha256', $id . '.' . $timestamp . '.' . $payload, $secret->reveal());
        $signature = $signer->sign($secret, $id, $payload, $timestamp);

        self::assertSame($expected, $signature);
        self::assertMatchesRegularExpression('/^v1=[0-9a-f]{64}$/', $signature);
        self::assertTrue($signer->verify($secret, $id, $payload, (string) $timestamp, $signature, $timestamp));
        self::assertTrue($signer->verify($secret, $id, $payload, (string) $timestamp, $signature, $timestamp + 300));
        self::assertTrue($signer->verify($secret, $id, $payload, (string) $timestamp, $signature, $timestamp - 300));

        // Header id is cryptographically bound to the signature.
        self::assertFalse($signer->verify($secret, 'evt_2', $payload, (string) $timestamp, $signature, $timestamp));
    }

    #[Test]
    public function legacySignaturesRequireExplicitOptIn(): void
    {
        $secret = WebhookSecret::generate();
        $payload = '{"event":"user.created"}';
        $timestamp = 1700000000;
        $legacy = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret->reveal());

        self::assertFalse((new WebhookSigner())->verify($secret, 'evt_1', $payload, (string) $timestamp, $legacy, $timestamp));

        $legacySigner = new WebhookSigner(allowLegacySignatures: true);
        self::assertTrue($legacySigner->verify($secret, 'evt_1', $payload, (string) $timestamp, $legacy, $timestamp));
        self::assertTrue($legacySigner->verify(
            $secret,
            'evt_1',
            $payload,
            (string) $timestamp,
            $legacySigner->sign($secret, 'evt_1', $payload, $timestamp),
            $timestamp,
        ));
    }

    #[Test]
    public function headersContainIdTimestampAndSignature(): void
    {
        $secret = WebhookSecret::generate();
        $signer = new WebhookSigner();
        $headers = $signer->headers($secret, 'evt_1', '{"a":1}', 1700000000);

        self::assertSame([
            'X-Webhook-Id' => 'evt_1',
            'X-Webhook-Timestamp' => '1700000000',
            'X-Webhook-Signature' => $signer->sign($secret, 'evt_1', '{"a":1}', 1700000000),
        ], $headers);
    }

    #[Test]
    public function rejectsTamperedPayloadSignatureTimestampAndId(): void
    {
        $secret = WebhookSecret::generate();
        $signer = new WebhookSigner();
        $payload = '{"event":"user.created"}';
        $timestamp = 1700000000;
        $signature = $signer->sign($secret, 'evt_1', $payload, $timestamp);

        self::assertFalse($signer->verify($secret, 'evt_1', '{"event":"user.deleted"}', (string) $timestamp, $signature, $timestamp));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) ($timestamp + 1), $signature, $timestamp));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, 'v1=' . str_repeat('0', 64), $timestamp));
        self::assertFalse($signer->verify(WebhookSecret::generate(), 'evt_1', $payload, (string) $timestamp, $signature, $timestamp));
        self::assertFalse($signer->verify($secret, '', $payload, (string) $timestamp, $signature, $timestamp));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, 'abc', $signature, $timestamp));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, '', $timestamp));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, 'v2=abc', $timestamp));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, 'v1=short', $timestamp));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, 'v1=' . str_repeat('z', 64), $timestamp));
    }

    #[Test]
    public function rejectsExpiredAndTooFarFutureTimestamps(): void
    {
        $secret = WebhookSecret::generate();
        $signer = new WebhookSigner();
        $payload = '{}';
        $timestamp = 1700000000;
        $signature = $signer->sign($secret, 'evt_1', $payload, $timestamp);

        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, $signature, $timestamp + 301));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, $signature, $timestamp - 301));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, $signature, $timestamp + 301, 300));
        self::assertFalse($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, $signature, $timestamp + 60, 30));
        self::assertTrue($signer->verify($secret, 'evt_1', $payload, (string) $timestamp, $signature, $timestamp + 60, 60));
    }

    #[Test]
    public function supportsSecretRotationWithMultipleSecretsAndMultipleSignatures(): void
    {
        $oldSecret = new WebhookSecret(str_repeat('o', 32));
        $newSecret = new WebhookSecret(str_repeat('n', 32));
        $signer = new WebhookSigner();
        $payload = '{"ok":true}';
        $timestamp = 1700000000;

        $signedWithOld = $signer->sign($oldSecret, 'evt_1', $payload, $timestamp);
        $signedWithNew = $signer->sign($newSecret, 'evt_1', $payload, $timestamp);

        self::assertTrue($signer->verify([$newSecret, $oldSecret], 'evt_1', $payload, (string) $timestamp, $signedWithOld, $timestamp));
        self::assertTrue($signer->verify([$newSecret, $oldSecret], 'evt_1', $payload, (string) $timestamp, $signedWithNew, $timestamp));
        self::assertFalse($signer->verify([$oldSecret], 'evt_1', $payload, (string) $timestamp, $signedWithNew, $timestamp));

        $combined = $signer->signature([$newSecret, $oldSecret], 'evt_1', $payload, $timestamp);
        self::assertSame($signedWithNew . ' ' . $signedWithOld, $combined);
        self::assertTrue($signer->verify($newSecret, 'evt_1', $payload, (string) $timestamp, $combined, $timestamp));
        self::assertTrue($signer->verify($oldSecret, 'evt_1', $payload, (string) $timestamp, $combined, $timestamp));
        self::assertTrue($signer->verify($newSecret, 'evt_1', $payload, (string) $timestamp, 'v2=ignored ' . $combined, $timestamp));
    }

    #[Test]
    public function rejectsEmptySecretListsAndNegativeTolerance(): void
    {
        $signer = new WebhookSigner();
        $secret = WebhookSecret::generate();

        foreach ([fn () => $signer->signature([], 'id', '{}', 1), fn () => $signer->verify([], 'id', '{}', '1', 'v1=x', 1)] as $call) {
            try {
                $call();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $signer->verify($secret, 'id', '{}', '1', 'v1=x', 1, -1);
    }

    #[Test]
    public function consumerVerifierChecksCaseInsensitiveHeadersAndTolerance(): void
    {
        $secret = WebhookSecret::generate();
        $signer = new WebhookSigner();
        $body = '{"event":"order.paid","data":{"id":1}}';
        $timestamp = 1700000000;
        $headers = [
            'x-webhook-id' => 'evt_9',
            'X-WEBHOOK-TIMESTAMP' => (string) $timestamp,
            'x-webhook-signature' => $signer->sign($secret, 'evt_9', $body, $timestamp),
        ];

        $verifier = new WebhookConsumerVerifier(
            $secret,
            tolerance: 60,
            clock: static fn (): int => $timestamp,
            allowInMemoryReplayStore: true,
        );
        self::assertTrue($verifier->verify($body, $headers));
        (new WebhookConsumerVerifier(
            $secret,
            tolerance: 60,
            clock: static fn (): int => $timestamp,
            allowInMemoryReplayStore: true,
        ))->verifyOrFail($body, $headers);

        // PSR-7 style list header values.
        $psrHeaders = [
            'X-Webhook-Id' => ['evt_9'],
            'X-Webhook-Timestamp' => [(string) $timestamp],
            'X-Webhook-Signature' => [$headers['x-webhook-signature']],
        ];
        self::assertTrue(
            (new WebhookConsumerVerifier(
                $secret,
                tolerance: 60,
                clock: static fn (): int => $timestamp,
                allowInMemoryReplayStore: true,
            ))->verify($body, $psrHeaders, $timestamp),
        );

        self::assertFalse($verifier->verify($body . ' ', $headers));
        self::assertFalse($verifier->verify($body, $headers, $timestamp + 61));
        self::assertFalse($verifier->verify($body, ['X-Webhook-Id' => 'evt_9']));
        self::assertFalse($verifier->verify($body, ['X-Webhook-Id' => 'evt_9', 'X-Webhook-Timestamp' => '', 'X-Webhook-Signature' => 'v1=x']));
        self::assertFalse($verifier->verify($body, [
            'X-Webhook-Id' => 'evt_9',
            'X-Webhook-Timestamp' => [(string) $timestamp],
            'X-Webhook-Signature' => ['v1=a', 'v1=b'],
        ]));
        self::assertFalse($verifier->verify($body, [
            'X-Webhook-Id' => 'evt_9',
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => 123,
        ]));

        $this->expectException(InvalidWebhookSignatureException::class);
        $verifier->verifyOrFail($body, $headers, $timestamp + 100);
    }

    #[Test]
    public function consumerVerifierSupportsRotatedSecretsAndValidatesConstruction(): void
    {
        $old = new WebhookSecret(str_repeat('a', 32));
        $new = new WebhookSecret(str_repeat('b', 32));
        $signer = new WebhookSigner();
        $timestamp = 1700000000;
        $body = '{}';
        $verifier = new WebhookConsumerVerifier(
            [$new, $old],
            $signer,
            300,
            static fn (): int => $timestamp,
            allowInMemoryReplayStore: true,
        );

        self::assertTrue($verifier->verify($body, [
            'X-Webhook-Id' => 'id',
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => $signer->sign($old, 'id', $body, $timestamp),
        ]));

        try {
            new WebhookConsumerVerifier([]);
            self::fail('Expected empty secrets rejection');
        } catch (\Renesans\Webhooks\Exception\InvalidWebhookSecretException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new WebhookConsumerVerifier($new, tolerance: -1);
    }

    #[Test]
    public function consumerVerifierRejectsPayloadIdMismatchAndReplays(): void
    {
        $secret = WebhookSecret::generate();
        $signer = new WebhookSigner();
        $timestamp = 1700000000;
        $body = '{"id":"evt_9","event":"order.paid","data":{"id":1}}';
        $headers = [
            'X-Webhook-Id' => 'evt_9',
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => $signer->sign($secret, 'evt_9', $body, $timestamp),
        ];

        $verifier = new WebhookConsumerVerifier(
            $secret,
            $signer,
            tolerance: 300,
            clock: static fn (): int => $timestamp,
            replayStore: new \Renesans\Webhooks\InMemoryWebhookReplayStore(),
            allowInMemoryReplayStore: true,
        );
        self::assertTrue($verifier->verify($body, $headers));
        self::assertFalse($verifier->verify($body, $headers), 'replay must be rejected');
        self::assertTrue($verifier->verify($body, $headers, $timestamp + 301) === false);

        $mismatchBody = '{"id":"evt_other","event":"order.paid"}';
        $mismatchHeaders = [
            'X-Webhook-Id' => 'evt_9',
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => $signer->sign($secret, 'evt_9', $mismatchBody, $timestamp),
        ];
        $freshVerifier = new WebhookConsumerVerifier(
            $secret,
            $signer,
            300,
            static fn (): int => $timestamp,
            allowInMemoryReplayStore: true,
        );
        self::assertFalse($freshVerifier->verify($mismatchBody, $mismatchHeaders));

        $nonJsonVerifier = new WebhookConsumerVerifier(
            $secret,
            $signer,
            300,
            static fn (): int => $timestamp,
            allowInMemoryReplayStore: true,
        );
        $plain = 'plain text payload';
        self::assertTrue($nonJsonVerifier->verify($plain, [
            'X-Webhook-Id' => 'evt_plain',
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => $signer->sign($secret, 'evt_plain', $plain, $timestamp),
        ]));
        self::assertTrue($freshVerifier->verify($body, [
            'X-Webhook-Id' => 'evt_9',
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => $signer->sign($secret, 'evt_9', $body, $timestamp),
        ]));
    }

    #[Test]
    public function inMemoryReplayStorePrunesExpiredEntries(): void
    {
        $store = new \Renesans\Webhooks\InMemoryWebhookReplayStore();
        self::assertTrue($store->remember('evt_1', 1000, 60));
        self::assertFalse($store->remember('evt_1', 1059, 60));
        self::assertTrue($store->remember('evt_1', 1060, 60));
        self::assertTrue($store->remember('evt_2', 1060, 60));
    }
}
