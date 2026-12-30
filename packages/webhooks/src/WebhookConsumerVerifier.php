<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\Webhooks\Exception\InvalidWebhookSecretException;
use Renesans\Webhooks\Exception\InvalidWebhookSignatureException;

final class WebhookConsumerVerifier
{
    /** @var list<WebhookSecret> */
    private readonly array $secrets;

    /** @var Closure(): int */
    private readonly Closure $clock;

    private readonly WebhookReplayStoreInterface $replayStore;

    /**
     * @param WebhookSecret|array<array-key, mixed> $secrets
     */
    public function __construct(
        WebhookSecret|array $secrets,
        private readonly WebhookSigner $signer = new WebhookSigner(),
        private readonly int $tolerance = WebhookSigner::DEFAULT_TOLERANCE,
        ?callable $clock = null,
        ?WebhookReplayStoreInterface $replayStore = null,
        bool $allowInMemoryReplayStore = false,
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

        if ($replayStore === null) {
            if (!$allowInMemoryReplayStore) {
                throw new InvalidArgumentException(
                    'WebhookConsumerVerifier requires an explicit WebhookReplayStoreInterface (for example JsonFileWebhookReplayStore or a shared Redis/database store) to prevent replays across workers; pass allowInMemoryReplayStore: true only for single-process/dev use.',
                );
            }

            $replayStore = new InMemoryWebhookReplayStore();
        } elseif ($replayStore instanceof InMemoryWebhookReplayStore && !$allowInMemoryReplayStore) {
            throw new InvalidArgumentException(
                'InMemoryWebhookReplayStore protects only a single process; pass allowInMemoryReplayStore: true explicitly for dev/single-process use or use a shared persistent replay store.',
            );
        }

        $this->replayStore = $replayStore;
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

        if (!$this->signer->verify(
            $this->secrets,
            $id,
            $rawBody,
            $timestamp,
            $signature,
            $currentTime,
            $this->tolerance,
        )) {
            return false;
        }

        if (!self::payloadIdMatches($rawBody, $id)) {
            return false;
        }

        try {
            if (!$this->replayStore->remember($id, $currentTime, max(1, $this->tolerance))) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        return true;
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

    private static function payloadIdMatches(string $rawBody, string $webhookId): bool
    {
        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return true;
        }

        if (!is_array($decoded) || array_is_list($decoded) || !array_key_exists('id', $decoded)) {
            return true;
        }

        return is_string($decoded['id']) && hash_equals($webhookId, $decoded['id']);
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
