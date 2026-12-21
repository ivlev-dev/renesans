<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Closure;
use InvalidArgumentException;
use Renesans\Webhooks\Exception\InvalidWebhookSecretException;
use Renesans\Webhooks\Exception\InvalidWebhookSignatureException;

final class WebhookConsumerVerifier
{
    /** @var list<WebhookSecret> */
    private readonly array $secrets;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param WebhookSecret|array<array-key, mixed> $secrets
     */
    public function __construct(
        WebhookSecret|array $secrets,
        private readonly WebhookSigner $signer = new WebhookSigner(),
        private readonly int $tolerance = WebhookSigner::DEFAULT_TOLERANCE,
        ?callable $clock = null,
    ) {
        if ($tolerance < 0) {
            throw new InvalidArgumentException('Webhook verification tolerance must not be negative');
        }

        $list = $secrets instanceof WebhookSecret ? [$secrets] : $secrets;

        if ($list === []) {
            throw new InvalidWebhookSecretException('At least one webhook secret is required for verification');
        }

        $normalized = [];

        foreach ($list as $secret) {
            if (!$secret instanceof WebhookSecret) {
                throw new InvalidWebhookSecretException('Webhook secrets must be WebhookSecret instances');
            }

            $normalized[] = $secret;
        }

        $this->secrets = $normalized;
        $clock = $clock === null ? static fn (): int => time() : Closure::fromCallable($clock);
        /** @var Closure(): int $clock */
        $this->clock = $clock;
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    public function verify(string $rawBody, array $headers, ?int $now = null): bool
    {
        $id = self::header($headers, WebhookSigner::HEADER_ID);

        if ($id === null) {
            return false;
        }

        $timestamp = self::header($headers, WebhookSigner::HEADER_TIMESTAMP);

        if ($timestamp === null) {
            return false;
        }

        $signature = self::header($headers, WebhookSigner::HEADER_SIGNATURE);

        if ($signature === null) {
            return false;
        }

        $currentTime = $now ?? ($this->clock)();

        return $this->signer->verify(
            $this->secrets,
            $id,
            $rawBody,
            $timestamp,
            $signature,
            $currentTime,
            $this->tolerance,
        );
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    public function verifyOrFail(string $rawBody, array $headers, ?int $now = null): void
    {
        if (!$this->verify($rawBody, $headers, $now)) {
            throw new InvalidWebhookSignatureException('Incoming webhook signature verification failed');
        }
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        $found = null;

        foreach ($headers as $key => $value) {
            if (!is_string($key) || strcasecmp($key, $name) !== 0) {
                continue;
            }

            if (is_string($value)) {
                $candidate = $value;
            } elseif (is_array($value) && count($value) === 1 && isset($value[0]) && is_string($value[0])) {
                $candidate = $value[0];
            } else {
                return null;
            }

            if ($found !== null && $found !== $candidate) {
                return null;
            }

            $found = $candidate;
        }

        return $found;
    }
}
