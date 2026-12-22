<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;

final class WebhookSigner
{
    public const string HEADER_ID = 'X-Webhook-Id';
    public const string HEADER_TIMESTAMP = 'X-Webhook-Timestamp';
    public const string HEADER_SIGNATURE = 'X-Webhook-Signature';
    public const string SIGNATURE_VERSION = 'v1';
    public const int DEFAULT_TOLERANCE = 300;

    /**
     * @param bool $allowLegacySignatures Accept legacy v1 signatures that did not bind X-Webhook-Id
     *        to the signed canonical string. Disabled by default; enable only during migration.
     */
    public function __construct(
        private readonly bool $allowLegacySignatures = false,
    ) {
    }

    public function sign(WebhookSecret $secret, string $webhookId, string $payload, int $timestamp): string
    {
        self::assertWebhookId($webhookId);

        return self::SIGNATURE_VERSION . '=' . self::compute($secret, $webhookId, $payload, $timestamp);
    }

    /**
     * Produces a space-delimited header value with one v1 signature per secret,
     * allowing a receiver to accept both the current and a rotated secret.
     *
     * @param WebhookSecret|array<array-key, mixed> $secrets
     */
    public function signature(WebhookSecret|array $secrets, string $webhookId, string $payload, int $timestamp): string
    {
        self::assertWebhookId($webhookId);

        $normalized = self::normalizeSecrets($secrets);
        $tokens = [];

        foreach ($normalized as $secret) {
            $tokens[] = self::SIGNATURE_VERSION . '=' . self::compute($secret, $webhookId, $payload, $timestamp);
        }

        return implode(' ', $tokens);
    }

    /**
     * @return array<string, string>
     */
    public function headers(WebhookSecret $secret, string $webhookId, string $payload, int $timestamp): array
    {
        return [
            self::HEADER_ID => $webhookId,
            self::HEADER_TIMESTAMP => (string) $timestamp,
            self::HEADER_SIGNATURE => $this->sign($secret, $webhookId, $payload, $timestamp),
        ];
    }

    /**
     * @param WebhookSecret|array<array-key, mixed> $secrets
     */
    public function verify(
        WebhookSecret|array $secrets,
        string $webhookId,
        string $payload,
        string $timestamp,
        string $signatureHeader,
        int $now,
        int $tolerance = self::DEFAULT_TOLERANCE,
    ): bool {
        if ($tolerance < 0) {
            throw new InvalidArgumentException('Webhook signature tolerance must not be negative');
        }

        if ($webhookId === '' || strlen($webhookId) > 191 || preg_match('/[\x00-\x1F\x7F]/', $webhookId) === 1) {
            return false;
        }

        if (preg_match('/^[0-9]{1,12}$/D', $timestamp) !== 1) {
            return false;
        }

        $sentAt = (int) $timestamp;

        if (abs($now - $sentAt) > $tolerance) {
            return false;
        }

        $normalized = self::normalizeSecrets($secrets);
        $header = trim($signatureHeader);

        if ($header === '') {
            return false;
        }

        $parts = preg_split('/\s+/', $header);

        if ($parts === false) {
            return false;
        }

        $candidateHex = [];

        foreach ($parts as $part) {
            if (!str_starts_with($part, self::SIGNATURE_VERSION . '=')) {
                continue;
            }

            $hex = substr($part, strlen(self::SIGNATURE_VERSION) + 1);

            if (strlen($hex) === 64 && ctype_xdigit($hex)) {
                $candidateHex[] = strtolower($hex);
            }
        }

        if ($candidateHex === []) {
            return false;
        }

        foreach ($normalized as $secret) {
            $expected = self::compute($secret, $webhookId, $payload, $sentAt);

            foreach ($candidateHex as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    return true;
                }
            }

            if ($this->allowLegacySignatures) {
                $legacy = self::computeLegacy($secret, $payload, $sentAt);

                foreach ($candidateHex as $candidate) {
                    if (hash_equals($legacy, $candidate)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param WebhookSecret|array<array-key, mixed> $secrets
     * @return list<WebhookSecret>
     */
    private static function normalizeSecrets(WebhookSecret|array $secrets): array
    {
        $list = $secrets instanceof WebhookSecret ? [$secrets] : $secrets;

        if ($list === []) {
            throw new InvalidArgumentException('At least one webhook secret is required');
        }

        $normalized = [];

        foreach ($list as $secret) {
            if (!$secret instanceof WebhookSecret) {
                throw new InvalidArgumentException('Webhook secrets must be WebhookSecret instances');
            }

            $normalized[] = $secret;
        }

        return $normalized;
    }

    private static function compute(WebhookSecret $secret, string $webhookId, string $payload, int $timestamp): string
    {
        return hash_hmac(
            'sha256',
            $webhookId . '.' . $timestamp . '.' . $payload,
            $secret->reveal(),
        );
    }

    private static function computeLegacy(WebhookSecret $secret, string $payload, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $payload, $secret->reveal());
    }

    private static function assertWebhookId(string $webhookId): void
    {
        if ($webhookId === '' || strlen($webhookId) > 191 || preg_match('/[\x00-\x1F\x7F]/', $webhookId) === 1) {
            throw new InvalidArgumentException('Webhook id must be a non-empty string without control characters');
        }
    }
}
