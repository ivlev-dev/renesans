<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Closure;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Http\Message\Request;
use Renesans\Webhooks\Exception\WebhookDeliveryException;
use Renesans\Webhooks\Exception\WebhookDnsResolutionException;
use Renesans\Webhooks\Internal\WebhookHttpTransport;
use Throwable;

use function Renesans\Coroutine\delay;

final class WebhookDispatcher
{
    private const int CLAIM_LEASE_SECONDS = 300;

    private readonly WebhookDeliveryPolicy $policy;

    private readonly WebhookSigner $signer;

    private readonly WebhookUrlPolicyInterface $urlPolicy;

    private readonly ClientInterface $httpClient;

    /** @var Closure */
    private readonly Closure $clock;

    /** @var Closure|null */
    private readonly ?Closure $sleeper;

    /**
     * @param (callable(): int)|null $clock Unix timestamp provider (for deterministic tests).
     * @param (callable(int): void)|null $sleeper Delay sleeper between retries.
     * @param bool $allowUnsafeRedirectingClient Unsafe development-only escape hatch that accepts a
     *        PSR-18 client without SafeWebhookHttpClientInterface (redirects inside that client are not
     *        controlled by the dispatcher; 3xx responses are still rejected).
     */
    public function __construct(
        private readonly WebhookStoreInterface $store,
        private readonly WebhookDeliveryStoreInterface $deliveryStore,
        ClientInterface $httpClient,
        ?WebhookDeliveryPolicy $policy = null,
        ?WebhookSigner $signer = null,
        ?WebhookUrlPolicyInterface $urlPolicy = null,
        ?callable $clock = null,
        ?callable $sleeper = null,
        bool $allowUnsafeRedirectingClient = false,
    ) {
        $this->policy = $policy ?? new WebhookDeliveryPolicy();
        $this->signer = $signer ?? new WebhookSigner();
        $this->urlPolicy = $urlPolicy ?? new SafeWebhookUrlPolicy();
        $this->httpClient = new WebhookHttpTransport(
            $httpClient,
            $this->urlPolicy,
            $allowUnsafeRedirectingClient,
        );
        $this->clock = $clock === null ? static fn (): int => time() : Closure::fromCallable($clock);
        $this->sleeper = $sleeper === null ? null : Closure::fromCallable($sleeper);
    }

    /**
     * Synchronously delivers an event to all matching enabled endpoints with retries and
     * dead-letter persistence for failed deliveries.
     *
     * Options: `webhookId` (explicit event webhook id), `deliveryId` (base delivery id;
     * when several endpoints match, `:<endpointId>` is appended), `maxAttempts` (1-20).
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     * @return list<DeliveryResult>
     */
    public function dispatch(string $event, array $data = [], array $options = []): array
    {
        WebhookEventMatcher::assertValidEventName($event);
        $endpoints = $this->store->listByEvent($event);

        if ($endpoints === []) {
            return [];
        }

        $parsed = $this->parseOptions($options, $this->policy->maxAttempts);
        $createdAt = $this->now();
        $payload = $this->encodePayload($parsed['webhookId'], $event, $data, $createdAt);
        $multiple = count($endpoints) > 1;
        $results = [];

        foreach ($endpoints as $endpoint) {
            $deliveryId = $this->deliveryIdFor($parsed['deliveryId'], $endpoint, $multiple);
            $results[] = $this->deliverWithRetries(
                endpoint: $endpoint,
                webhookId: $parsed['webhookId'],
                deliveryId: $deliveryId,
                event: $event,
                payload: $payload,
                maxAttempts: $parsed['maxAttempts'],
                createdAt: $createdAt,
                attemptsAlready: 0,
            );
        }

        return $results;
    }

    /**
     * Enqueues one delivery job per matching endpoint without performing HTTP requests.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     * @return list<WebhookDeliveryJob>
     */
    public function enqueue(
        WebhookQueueInterface $queue,
        string $event,
        array $data = [],
        array $options = [],
    ): array {
        WebhookEventMatcher::assertValidEventName($event);
        $endpoints = $this->store->listByEvent($event);

        if ($endpoints === []) {
            return [];
        }

        $parsed = $this->parseOptions($options, $this->policy->maxAttempts);
        $createdAt = $this->now();
        $payload = $this->encodePayload($parsed['webhookId'], $event, $data, $createdAt);
        $multiple = count($endpoints) > 1;
        $jobs = [];

        foreach ($endpoints as $endpoint) {
            $job = new WebhookDeliveryJob(
                deliveryId: $this->deliveryIdFor($parsed['deliveryId'], $endpoint, $multiple),
                webhookId: $parsed['webhookId'],
                endpointId: $endpoint->id,
                event: $event,
                payload: $payload,
                maxAttempts: $parsed['maxAttempts'],
                createdAt: $createdAt,
            );
            $queue->push($job);
            $jobs[] = $job;
        }

        return $jobs;
    }

    /**
     * Processes a queued delivery job, continuing its retry budget and persisting
     * dead-letter state on failure. Terminal records are not re-sent.
     */
    public function deliverJob(WebhookDeliveryJob $job): DeliveryResult
    {
        $existing = $this->deliveryStore->find($job->deliveryId);

        if ($existing !== null && $existing->terminal) {
            return new DeliveryResult(
                deliveryId: $job->deliveryId,
                webhookId: $job->webhookId,
                endpointId: $job->endpointId,
                event: $job->event,
                success: false,
                statusCode: $existing->lastStatusCode,
                attempts: $existing->attempts,
                maxAttempts: $existing->maxAttempts,
                durationMs: 0.0,
                error: $existing->lastError ?? 'Webhook delivery already marked terminal',
                responseSnippet: $existing->lastResponseSnippet,
                retryable: false,
                terminal: true,
                nextAttemptAt: null,
            );
        }

        $endpoint = $this->store->find($job->endpointId);
        $now = $this->now();

        if ($endpoint === null || !$endpoint->enabled) {
            $error = $endpoint === null
                ? 'Webhook endpoint no longer exists'
                : 'Webhook endpoint is disabled';
            $attempts = $existing !== null ? $existing->attempts : 0;
            $maxAttempts = $existing !== null ? $existing->maxAttempts : $job->maxAttempts;
            $createdAt = $existing !== null ? $existing->createdAt : $job->createdAt;

            $record = new WebhookDeliveryRecord(
                deliveryId: $job->deliveryId,
                webhookId: $job->webhookId,
                endpointId: $job->endpointId,
                event: $job->event,
                payload: $job->payload,
                attempts: $attempts,
                maxAttempts: $maxAttempts,
                nextAttemptAt: 0,
                lastStatusCode: $existing?->lastStatusCode,
                lastError: $error,
                terminal: true,
                createdAt: $createdAt,
                updatedAt: $now,
                lastResponseSnippet: $existing?->lastResponseSnippet,
            );
            $this->deliveryStore->save($record);

            return new DeliveryResult(
                deliveryId: $job->deliveryId,
                webhookId: $job->webhookId,
                endpointId: $job->endpointId,
                event: $job->event,
                success: false,
                statusCode: $existing?->lastStatusCode,
                attempts: $attempts,
                maxAttempts: $maxAttempts,
                durationMs: 0.0,
                error: $error,
                responseSnippet: $existing?->lastResponseSnippet,
                retryable: false,
                terminal: true,
                nextAttemptAt: null,
            );
        }

        $attemptsAlready = $existing !== null ? $existing->attempts : 0;
        $maxAttempts = $existing !== null ? $existing->maxAttempts : $job->maxAttempts;
        $createdAt = $existing !== null ? $existing->createdAt : $job->createdAt;

        if ($attemptsAlready >= $maxAttempts) {
            $error = $existing !== null && $existing->lastError !== null
                ? $existing->lastError
                : 'Webhook delivery attempts exhausted';

            if ($existing !== null) {
                $this->deliveryStore->save($existing->withAttempt(
                    attempts: $attemptsAlready,
                    nextAttemptAt: 0,
                    lastStatusCode: $existing->lastStatusCode,
                    lastError: $error,
                    terminal: true,
                    updatedAt: $now,
                    lastResponseSnippet: $existing->lastResponseSnippet,
                ));
            }

            return new DeliveryResult(
                deliveryId: $job->deliveryId,
                webhookId: $job->webhookId,
                endpointId: $job->endpointId,
                event: $job->event,
                success: false,
                statusCode: $existing?->lastStatusCode,
                attempts: $attemptsAlready,
                maxAttempts: $maxAttempts,
                durationMs: 0.0,
                error: $error,
                responseSnippet: $existing?->lastResponseSnippet,
                retryable: false,
                terminal: true,
                nextAttemptAt: null,
            );
        }

        if ($this->deliveryStore instanceof ClaimableWebhookDeliveryStoreInterface) {
            $candidate = new WebhookDeliveryRecord(
                deliveryId: $job->deliveryId,
                webhookId: $job->webhookId,
                endpointId: $job->endpointId,
                event: $job->event,
                payload: $job->payload,
                attempts: 0,
                maxAttempts: $maxAttempts,
                nextAttemptAt: $now,
                lastStatusCode: $existing?->lastStatusCode,
                lastError: $existing?->lastError,
                terminal: false,
                createdAt: $createdAt,
                updatedAt: $now,
                lastResponseSnippet: $existing?->lastResponseSnippet,
            );
            $claimed = $this->deliveryStore->claim(
                $job->deliveryId,
                $candidate,
                $now,
                $now + self::CLAIM_LEASE_SECONDS,
            );

            if ($claimed === null) {
                $fresh = $this->deliveryStore->find($job->deliveryId);

                if ($fresh !== null && $fresh->terminal) {
                    return new DeliveryResult(
                        deliveryId: $job->deliveryId,
                        webhookId: $job->webhookId,
                        endpointId: $job->endpointId,
                        event: $job->event,
                        success: false,
                        statusCode: $fresh->lastStatusCode,
                        attempts: $fresh->attempts,
                        maxAttempts: $fresh->maxAttempts,
                        durationMs: 0.0,
                        error: $fresh->lastError ?? 'Webhook delivery already marked terminal',
                        responseSnippet: $fresh->lastResponseSnippet,
                        retryable: false,
                        terminal: true,
                        nextAttemptAt: null,
                    );
                }

                return new DeliveryResult(
                    deliveryId: $job->deliveryId,
                    webhookId: $job->webhookId,
                    endpointId: $job->endpointId,
                    event: $job->event,
                    success: false,
                    statusCode: $fresh?->lastStatusCode,
                    attempts: $fresh !== null ? $fresh->attempts : $attemptsAlready,
                    maxAttempts: $fresh !== null ? $fresh->maxAttempts : $maxAttempts,
                    durationMs: 0.0,
                    error: 'Webhook delivery is already in progress',
                    responseSnippet: $fresh?->lastResponseSnippet,
                    retryable: true,
                    terminal: false,
                    nextAttemptAt: $fresh?->nextAttemptAt,
                );
            }

            $attemptsAlready = $claimed->attempts;
            $maxAttempts = $claimed->maxAttempts;
            $createdAt = $claimed->createdAt;
        }

        return $this->deliverWithRetries(
            endpoint: $endpoint,
            webhookId: $job->webhookId,
            deliveryId: $job->deliveryId,
            event: $job->event,
            payload: $job->payload,
            maxAttempts: $maxAttempts,
            createdAt: $createdAt,
            attemptsAlready: $attemptsAlready,
        );
    }

    /**
     * Performs one retry attempt for each due dead-letter record.
     *
     * @return list<DeliveryResult>
     */
    public function retryFailed(?int $now = null, ?int $limit = null): array
    {
        $current = $now ?? $this->now();
        $records = $this->deliveryStore->listDue($current, $limit);
        $results = [];

        foreach ($records as $record) {
            if ($this->deliveryStore instanceof ClaimableWebhookDeliveryStoreInterface) {
                $claimed = $this->deliveryStore->claim(
                    $record->deliveryId,
                    null,
                    $current,
                    $current + self::CLAIM_LEASE_SECONDS,
                );

                if ($claimed === null) {
                    continue;
                }

                $record = $claimed;
            }

            $results[] = $this->retryRecord($record, $current);
        }

        return $results;
    }

    /**
     * @return list<WebhookDeliveryRecord>
     */
    public function listFailed(?int $limit = null): array
    {
        return $this->deliveryStore->listFailed($limit);
    }

    public function deleteFailed(string $deliveryId): bool
    {
        return $this->deliveryStore->deleteFailed($deliveryId);
    }

    private function retryRecord(WebhookDeliveryRecord $record, int $now): DeliveryResult
    {
        $endpoint = $this->store->find($record->endpointId);

        if ($endpoint === null || !$endpoint->enabled) {
            $error = $endpoint === null
                ? 'Webhook endpoint no longer exists'
                : 'Webhook endpoint is disabled';
            $terminal = $record->withAttempt(
                attempts: $record->attempts,
                nextAttemptAt: 0,
                lastStatusCode: $record->lastStatusCode,
                lastError: $error,
                terminal: true,
                updatedAt: $now,
                lastResponseSnippet: $record->lastResponseSnippet,
            );
            $this->deliveryStore->save($terminal);

            return new DeliveryResult(
                deliveryId: $record->deliveryId,
                webhookId: $record->webhookId,
                endpointId: $record->endpointId,
                event: $record->event,
                success: false,
                statusCode: $record->lastStatusCode,
                attempts: $record->attempts,
                maxAttempts: $record->maxAttempts,
                durationMs: 0.0,
                error: $error,
                responseSnippet: $record->lastResponseSnippet,
                retryable: false,
                terminal: true,
                nextAttemptAt: null,
            );
        }

        $attemptNumber = $record->attempts + 1;

        if ($attemptNumber > $record->maxAttempts) {
            $terminal = $record->withAttempt(
                attempts: $record->attempts,
                nextAttemptAt: 0,
                lastStatusCode: $record->lastStatusCode,
                lastError: $record->lastError ?? 'Webhook delivery attempts exhausted',
                terminal: true,
                updatedAt: $now,
                lastResponseSnippet: $record->lastResponseSnippet,
            );
            $this->deliveryStore->save($terminal);

            return new DeliveryResult(
                deliveryId: $record->deliveryId,
                webhookId: $record->webhookId,
                endpointId: $record->endpointId,
                event: $record->event,
                success: false,
                statusCode: $record->lastStatusCode,
                attempts: $record->attempts,
                maxAttempts: $record->maxAttempts,
                durationMs: 0.0,
                error: $record->lastError ?? 'Webhook delivery attempts exhausted',
                responseSnippet: $record->lastResponseSnippet,
                retryable: false,
                terminal: true,
                nextAttemptAt: null,
            );
        }

        $outcome = $this->attemptOnce(
            endpoint: $endpoint,
            webhookId: $record->webhookId,
            event: $record->event,
            payload: $record->payload,
            deliveryId: $record->deliveryId,
            attempt: $attemptNumber,
            maxAttempts: $record->maxAttempts,
            now: $now,
        );

        if ($outcome['success']) {
            $this->deliveryStore->deleteFailed($record->deliveryId);

            return new DeliveryResult(
                deliveryId: $record->deliveryId,
                webhookId: $record->webhookId,
                endpointId: $record->endpointId,
                event: $record->event,
                success: true,
                statusCode: $outcome['statusCode'],
                attempts: $attemptNumber,
                maxAttempts: $record->maxAttempts,
                durationMs: $outcome['durationMs'],
                error: null,
                responseSnippet: $outcome['snippet'],
                retryable: false,
                terminal: true,
                nextAttemptAt: null,
            );
        }

        if ($outcome['gone'] && $this->policy->disableEndpointOnGone) {
            $this->store->save($endpoint->withEnabled(false, $now));
        }

        $canRetry = $outcome['retryable'] && $attemptNumber < $record->maxAttempts && !$outcome['gone'];
        $nextAttemptAt = $canRetry ? $now + $this->policy->delayForAttempt($attemptNumber) : 0;
        $updated = $record->withAttempt(
            attempts: $attemptNumber,
            nextAttemptAt: $nextAttemptAt,
            lastStatusCode: $outcome['statusCode'],
            lastError: $outcome['error'],
            terminal: !$canRetry,
            updatedAt: $now,
            lastResponseSnippet: $outcome['snippet'],
        );
        $this->deliveryStore->save($updated);

        return new DeliveryResult(
            deliveryId: $record->deliveryId,
            webhookId: $record->webhookId,
            endpointId: $record->endpointId,
            event: $record->event,
            success: false,
            statusCode: $outcome['statusCode'],
            attempts: $attemptNumber,
            maxAttempts: $record->maxAttempts,
            durationMs: $outcome['durationMs'],
            error: $outcome['error'],
            responseSnippet: $outcome['snippet'],
            retryable: $outcome['retryable'],
            terminal: !$canRetry,
            nextAttemptAt: $canRetry ? $nextAttemptAt : null,
        );
    }

    private function deliverWithRetries(
        WebhookEndpoint $endpoint,
        string $webhookId,
        string $deliveryId,
        string $event,
        string $payload,
        int $maxAttempts,
        int $createdAt,
        int $attemptsAlready,
    ): DeliveryResult {
        $attempt = $attemptsAlready;
        $totalDurationMs = 0.0;

        while (true) {
            $attempt++;
            $now = $this->now();
            $outcome = $this->attemptOnce(
                endpoint: $endpoint,
                webhookId: $webhookId,
                event: $event,
                payload: $payload,
                deliveryId: $deliveryId,
                attempt: $attempt,
                maxAttempts: $maxAttempts,
                now: $now,
            );
            $totalDurationMs += $outcome['durationMs'];

            if ($outcome['success']) {
                $this->deliveryStore->deleteFailed($deliveryId);

                return new DeliveryResult(
                    deliveryId: $deliveryId,
                    webhookId: $webhookId,
                    endpointId: $endpoint->id,
                    event: $event,
                    success: true,
                    statusCode: $outcome['statusCode'],
                    attempts: $attempt,
                    maxAttempts: $maxAttempts,
                    durationMs: $totalDurationMs,
                    error: null,
                    responseSnippet: $outcome['snippet'],
                    retryable: false,
                    terminal: true,
                    nextAttemptAt: null,
                );
            }

            if ($outcome['gone'] && $this->policy->disableEndpointOnGone && $endpoint->enabled) {
                $endpoint = $endpoint->withEnabled(false, $now);
                $this->store->save($endpoint);
            }

            $canRetry = $outcome['retryable'] && $attempt < $maxAttempts && !$outcome['gone'];
            $delay = $canRetry ? $this->policy->delayForAttempt($attempt) : 0;
            $nextAttemptAt = $canRetry ? $now + $delay : 0;
            $record = new WebhookDeliveryRecord(
                deliveryId: $deliveryId,
                webhookId: $webhookId,
                endpointId: $endpoint->id,
                event: $event,
                payload: $payload,
                attempts: $attempt,
                maxAttempts: $maxAttempts,
                nextAttemptAt: $nextAttemptAt,
                lastStatusCode: $outcome['statusCode'],
                lastError: $outcome['error'],
                terminal: !$canRetry,
                createdAt: $createdAt,
                updatedAt: $now,
                lastResponseSnippet: $outcome['snippet'],
            );
            $this->deliveryStore->save($record);

            if (!$canRetry) {
                return new DeliveryResult(
                    deliveryId: $deliveryId,
                    webhookId: $webhookId,
                    endpointId: $endpoint->id,
                    event: $event,
                    success: false,
                    statusCode: $outcome['statusCode'],
                    attempts: $attempt,
                    maxAttempts: $maxAttempts,
                    durationMs: $totalDurationMs,
                    error: $outcome['error'],
                    responseSnippet: $outcome['snippet'],
                    retryable: $outcome['retryable'],
                    terminal: true,
                    nextAttemptAt: null,
                );
            }

            if (!$this->pauseBeforeRetry($delay)) {
                return new DeliveryResult(
                    deliveryId: $deliveryId,
                    webhookId: $webhookId,
                    endpointId: $endpoint->id,
                    event: $event,
                    success: false,
                    statusCode: $outcome['statusCode'],
                    attempts: $attempt,
                    maxAttempts: $maxAttempts,
                    durationMs: $totalDurationMs,
                    error: $outcome['error'],
                    responseSnippet: $outcome['snippet'],
                    retryable: $outcome['retryable'],
                    terminal: false,
                    nextAttemptAt: $nextAttemptAt,
                );
            }
        }
    }

    private function pauseBeforeRetry(int $delaySeconds): bool
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($delaySeconds);

            return true;
        }

        if ($delaySeconds <= 0) {
            return true;
        }

        if (Coroutine::getCurrent() !== null) {
            delay($delaySeconds);

            return true;
        }

        return false;
    }

    /**
     * @return array{
     *     success: bool,
     *     statusCode: ?int,
     *     error: ?string,
     *     snippet: ?string,
     *     retryable: bool,
     *     gone: bool,
     *     durationMs: float
     * }
     */
    private function attemptOnce(
        WebhookEndpoint $endpoint,
        string $webhookId,
        string $event,
        string $payload,
        string $deliveryId,
        int $attempt,
        int $maxAttempts,
        int $now,
    ): array {
        try {
            $this->urlPolicy->assertAllowed($endpoint->url);
        } catch (WebhookDnsResolutionException $error) {
            return [
                'success' => false,
                'statusCode' => null,
                'error' => self::errorMessage('Webhook URL resolution failed: ', $error),
                'snippet' => null,
                'retryable' => true,
                'gone' => false,
                'durationMs' => 0.0,
            ];
        } catch (Throwable $error) {
            return [
                'success' => false,
                'statusCode' => null,
                'error' => self::errorMessage('Webhook URL blocked: ', $error),
                'snippet' => null,
                'retryable' => false,
                'gone' => false,
                'durationMs' => 0.0,
            ];
        }

        $headers = $endpoint->headers;
        $hasUserAgent = false;

        foreach (array_keys($headers) as $name) {
            if (strcasecmp($name, 'User-Agent') === 0) {
                $hasUserAgent = true;
                break;
            }
        }

        if (!$hasUserAgent) {
            $headers['User-Agent'] = $this->policy->userAgent;
        }

        $headers['Content-Type'] = 'application/json';
        $headers[WebhookSigner::HEADER_ID] = $webhookId;
        $headers[WebhookSigner::HEADER_TIMESTAMP] = (string) $now;
        $headers[WebhookSigner::HEADER_SIGNATURE] = $this->signer->sign(
            $endpoint->secret,
            $webhookId,
            $payload,
            $now,
        );
        $headers['X-Webhook-Event'] = $event;

        $request = new Request('POST', $endpoint->url, $headers, $payload);
        $startedAt = hrtime(true);

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $error) {
            $durationMs = (hrtime(true) - $startedAt) / 1_000_000;

            return [
                'success' => false,
                'statusCode' => null,
                'error' => self::errorMessage('Webhook delivery failed: ', $error),
                'snippet' => null,
                'retryable' => true,
                'gone' => false,
                'durationMs' => $durationMs,
            ];
        }

        $statusCode = $response->getStatusCode();
        $snippet = $this->readResponseSnippet($response);
        $durationMs = (hrtime(true) - $startedAt) / 1_000_000;

        if ($statusCode >= 200 && $statusCode < 300) {
            return [
                'success' => true,
                'statusCode' => $statusCode,
                'error' => null,
                'snippet' => $snippet,
                'retryable' => false,
                'gone' => false,
                'durationMs' => $durationMs,
            ];
        }

        if ($statusCode >= 300 && $statusCode < 400) {
            return [
                'success' => false,
                'statusCode' => $statusCode,
                'error' => sprintf('Webhook endpoint responded with redirect HTTP %d; redirects are not followed', $statusCode),
                'snippet' => $snippet,
                'retryable' => false,
                'gone' => false,
                'durationMs' => $durationMs,
            ];
        }

        if ($statusCode === 410) {
            return [
                'success' => false,
                'statusCode' => $statusCode,
                'error' => 'Webhook endpoint responded with HTTP 410 Gone',
                'snippet' => $snippet,
                'retryable' => false,
                'gone' => true,
                'durationMs' => $durationMs,
            ];
        }

        $retryable = $statusCode === 408 || $statusCode === 429 || $statusCode >= 500;

        return [
            'success' => false,
            'statusCode' => $statusCode,
            'error' => sprintf('Webhook endpoint responded with HTTP %d', $statusCode),
            'snippet' => $snippet,
            'retryable' => $retryable,
            'gone' => false,
            'durationMs' => $durationMs,
        ];
    }

    private function readResponseSnippet(ResponseInterface $response): ?string
    {
        $limit = min($this->policy->maxResponseBytes, $this->policy->responseSnippetBytes);
        $body = $response->getBody();

        if ($limit <= 0) {
            try {
                $body->close();
            } catch (Throwable) {
                // Best-effort body close; the response body is diagnostic only.
            }

            return null;
        }

        $buffer = '';

        try {
            if (!$body->isReadable()) {
                return null;
            }

            if ($body->isSeekable()) {
                try {
                    $body->rewind();
                } catch (Throwable) {
                    // Best-effort rewind before reading the diagnostic body.
                }
            }

            $remaining = $limit;

            while ($remaining > 0 && !$body->eof()) {
                $chunk = $body->read(min(8192, $remaining));

                if ($chunk === '') {
                    break;
                }

                $buffer .= $chunk;
                $remaining -= strlen($chunk);
            }
        } catch (Throwable) {
            // Response body is best-effort diagnostic information only.
        } finally {
            try {
                $body->close();
            } catch (Throwable) {
                // Best-effort body close; the response body is diagnostic only.
            }
        }

        return $buffer === '' ? null : $buffer;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{webhookId: string, deliveryId: ?string, maxAttempts: int}
     */
    private function parseOptions(array $options, int $policyMaxAttempts): array
    {
        $webhookId = isset($options['webhookId']) ? $options['webhookId'] : null;

        if ($webhookId !== null) {
            if (!is_string($webhookId)) {
                throw new InvalidArgumentException("Webhook option 'webhookId' must be a string");
            }

            WebhookId::assertValid($webhookId, 'Webhook id');
        } else {
            $webhookId = WebhookId::generate();
        }

        $deliveryId = $options['deliveryId'] ?? null;

        if ($deliveryId !== null) {
            if (!is_string($deliveryId)) {
                throw new InvalidArgumentException("Webhook option 'deliveryId' must be a string");
            }

            WebhookId::assertValid($deliveryId, 'Webhook delivery id');
        }

        $maxAttempts = $policyMaxAttempts;

        if (array_key_exists('maxAttempts', $options)) {
            $value = $options['maxAttempts'];

            if (!is_int($value) || $value < 1 || $value > 20) {
                throw new InvalidArgumentException("Webhook option 'maxAttempts' must be an integer between 1 and 20");
            }

            $maxAttempts = $value;
        }

        return [
            'webhookId' => $webhookId,
            'deliveryId' => $deliveryId,
            'maxAttempts' => $maxAttempts,
        ];
    }

    private function deliveryIdFor(?string $baseDeliveryId, WebhookEndpoint $endpoint, bool $multiple): string
    {
        if ($baseDeliveryId === null) {
            return WebhookId::generate();
        }

        $deliveryId = $multiple ? $baseDeliveryId . ':' . $endpoint->id : $baseDeliveryId;
        WebhookId::assertValid($deliveryId, 'Webhook delivery id');

        return $deliveryId;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encodePayload(string $webhookId, string $event, array $data, int $createdAt): string
    {
        try {
            return json_encode(
                [
                    'id' => $webhookId,
                    'event' => $event,
                    'created_at' => $createdAt,
                    'data' => $data,
                ],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $error) {
            throw new WebhookDeliveryException('Unable to encode webhook payload: ' . $error->getMessage(), 0, $error);
        }
    }

    private static function errorMessage(string $prefix, Throwable $error): string
    {
        $message = $prefix . $error->getMessage();

        if (strlen($message) > 1000) {
            return substr($message, 0, 1000);
        }

        return $message;
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
