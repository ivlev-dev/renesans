# Пакет `renesans/webhooks`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Webhooks`, `Renesans\Webhooks\Exception`. Публичных типов: 38.

## `Renesans\Webhooks\ClaimableWebhookDeliveryStoreInterface`

**interface** · namespace `Renesans\Webhooks`

- Расширяет интерфейсы: `Renesans\Webhooks\WebhookDeliveryStoreInterface`

**Methods**

- `public function claim(string $deliveryId, ?Renesans\Webhooks\WebhookDeliveryRecord $candidate, int $now, int $leaseUntil): ?Renesans\Webhooks\WebhookDeliveryRecord`

## `Renesans\Webhooks\DeliveryResult`

**final readonly class** · namespace `Renesans\Webhooks`

**Properties**

- `public readonly ?int $nextAttemptAt`
- `public readonly ?int $statusCode`
- `public readonly ?string $error`
- `public readonly ?string $responseSnippet`
- `public readonly bool $retryable`
- `public readonly bool $success`
- `public readonly bool $terminal`
- `public readonly float $durationMs`
- `public readonly int $attempts`
- `public readonly int $maxAttempts`
- `public readonly string $deliveryId`
- `public readonly string $endpointId`
- `public readonly string $event`
- `public readonly string $webhookId`

**Methods**

- `public function __construct(string $deliveryId, string $webhookId, string $endpointId, string $event, bool $success, ?int $statusCode, int $attempts, int $maxAttempts, float $durationMs, ?string $error = null, ?string $responseSnippet = null, bool $retryable = false, bool $terminal = true, ?int $nextAttemptAt = null)`
- `public function isSuccess(): bool`
- `public function toArray(): array`

## `Renesans\Webhooks\Exception\InvalidWebhookEndpointException`

**final class** · namespace `Renesans\Webhooks\Exception`

- Наследует: `Renesans\Webhooks\Exception\WebhookException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Webhooks\Exception\InvalidWebhookSecretException`

**final class** · namespace `Renesans\Webhooks\Exception`

- Наследует: `Renesans\Webhooks\Exception\WebhookException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Webhooks\Exception\InvalidWebhookSignatureException`

**final class** · namespace `Renesans\Webhooks\Exception`

- Наследует: `Renesans\Webhooks\Exception\WebhookException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Webhooks\Exception\WebhookDeliveryException`

**final class** · namespace `Renesans\Webhooks\Exception`

- Наследует: `Renesans\Webhooks\Exception\WebhookException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Webhooks\Exception\WebhookDnsResolutionException`

**final class** · namespace `Renesans\Webhooks\Exception`

- Наследует: `Renesans\Webhooks\Exception\WebhookUrlBlockedException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Webhooks\Exception\WebhookException`

**class** · namespace `Renesans\Webhooks\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Webhooks\Exception\WebhookStoreException`

**final class** · namespace `Renesans\Webhooks\Exception`

- Наследует: `Renesans\Webhooks\Exception\WebhookException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Webhooks\Exception\WebhookUrlBlockedException`

**class** · namespace `Renesans\Webhooks\Exception`

- Наследует: `Renesans\Webhooks\Exception\WebhookException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Webhooks\InMemoryWebhookDeliveryStore`

**final class** · namespace `Renesans\Webhooks`

- Реализует: `Renesans\Webhooks\ClaimableWebhookDeliveryStoreInterface`, `Renesans\Webhooks\WebhookDeliveryStoreInterface`

**Methods**

- `public function claim(string $deliveryId, ?Renesans\Webhooks\WebhookDeliveryRecord $candidate, int $now, int $leaseUntil): ?Renesans\Webhooks\WebhookDeliveryRecord`
- `public function clear(): void`
- `public function count(): int`
- `public function deleteFailed(string $deliveryId): bool`
- `public function find(string $deliveryId): ?Renesans\Webhooks\WebhookDeliveryRecord`
- `public function listDue(int $now, ?int $limit = null): array`
- `public function listFailed(?int $limit = null): array`
- `public function save(Renesans\Webhooks\WebhookDeliveryRecord $record): void`

## `Renesans\Webhooks\InMemoryWebhookQueue`

**final class** · namespace `Renesans\Webhooks`

- Реализует: `Renesans\Webhooks\WebhookQueueInterface`

**Methods**

- `public function __construct(?callable $clock = null)`
- `public function clear(): void`
- `public function count(): int`
- `public function jobs(): array`
- `public function pop(?int $now = null): ?Renesans\Webhooks\WebhookDeliveryJob`
- `public function push(Renesans\Webhooks\WebhookDeliveryJob $job, int $delaySeconds = 0): string`

## `Renesans\Webhooks\InMemoryWebhookReplayStore`

**final class** · namespace `Renesans\Webhooks`

- Реализует: `Renesans\Webhooks\WebhookReplayStoreInterface`

**Methods**

- `public function remember(string $webhookId, int $now, int $ttlSeconds): bool`

## `Renesans\Webhooks\InMemoryWebhookStore`

**final class** · namespace `Renesans\Webhooks`

- Реализует: `Renesans\Webhooks\WebhookStoreInterface`

**Methods**

- `public function clear(): void`
- `public function delete(string $id): bool`
- `public function find(string $id): ?Renesans\Webhooks\WebhookEndpoint`
- `public function list(): array`
- `public function listByEvent(string $event): array`
- `public function save(Renesans\Webhooks\WebhookEndpoint $endpoint): void`

## `Renesans\Webhooks\JsonFileWebhookDeliveryStore`

**final class** · namespace `Renesans\Webhooks`

- Реализует: `Renesans\Webhooks\ClaimableWebhookDeliveryStoreInterface`, `Renesans\Webhooks\WebhookDeliveryStoreInterface`

**Cases / Constants**

- `public const int DEFAULT_COMPACT_AFTER_OPS = 1000`
- `public const int DEFAULT_MAX_RECORDS = 10000`
- `public const int DEFAULT_TERMINAL_RETENTION_SECONDS = 604800`

**Methods**

- `public function __construct(string $path, ?int $maxRecords = self::DEFAULT_MAX_RECORDS, ?int $terminalRetentionSeconds = self::DEFAULT_TERMINAL_RETENTION_SECONDS, int $compactAfterOps = self::DEFAULT_COMPACT_AFTER_OPS)`
- `public function claim(string $deliveryId, ?Renesans\Webhooks\WebhookDeliveryRecord $candidate, int $now, int $leaseUntil): ?Renesans\Webhooks\WebhookDeliveryRecord`
- `public function compact(): void`
- `public function count(): int`
- `public function deleteFailed(string $deliveryId): bool`
- `public function find(string $deliveryId): ?Renesans\Webhooks\WebhookDeliveryRecord`
- `public function listDue(int $now, ?int $limit = null): array`
- `public function listFailed(?int $limit = null): array`
- `public function path(): string`
- `public function save(Renesans\Webhooks\WebhookDeliveryRecord $record): void`

## `Renesans\Webhooks\JsonFileWebhookReplayStore`

**final class** · namespace `Renesans\Webhooks`

- Реализует: `Renesans\Webhooks\WebhookReplayStoreInterface`

**Cases / Constants**

- `public const int DEFAULT_COMPACT_AFTER_OPS = 1000`
- `public const int DEFAULT_MAX_ENTRIES = 100000`

**Methods**

- `public function __construct(string $path, int $maxEntries = self::DEFAULT_MAX_ENTRIES, int $compactAfterOps = self::DEFAULT_COMPACT_AFTER_OPS)`
- `public function compact(): void`
- `public function path(): string`
- `public function remember(string $webhookId, int $now, int $ttlSeconds): bool`

## `Renesans\Webhooks\JsonFileWebhookStore`

**final class** · namespace `Renesans\Webhooks`

- Реализует: `Renesans\Webhooks\WebhookStoreInterface`

**Cases / Constants**

- `public const int DEFAULT_COMPACT_AFTER_OPS = 1000`
- `public const int DEFAULT_MAX_ENDPOINTS = 10000`

**Methods**

- `public function __construct(string $path, ?int $maxEndpoints = self::DEFAULT_MAX_ENDPOINTS, int $compactAfterOps = self::DEFAULT_COMPACT_AFTER_OPS)`
- `public function compact(): void`
- `public function delete(string $id): bool`
- `public function find(string $id): ?Renesans\Webhooks\WebhookEndpoint`
- `public function list(): array`
- `public function listByEvent(string $event): array`
- `public function path(): string`
- `public function save(Renesans\Webhooks\WebhookEndpoint $endpoint): void`

## `Renesans\Webhooks\SafeWebhookHttpClientInterface`

**interface** · namespace `Renesans\Webhooks`

Marker interface for PSR-18 clients that guarantee non-redirecting webhook delivery. Implementations MUST NOT follow HTTP redirects automatically: every 3xx response (including its Location header) must be returned to the caller as-is, without retrying or forwarding the request to another URL. WebhookDispatcher rejects clients without this marker unless allowUnsafeRedirectingClient is explicitly enabled for local development.

- Расширяет интерфейсы: `Psr\Http\Client\ClientInterface`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Webhooks\SafeWebhookUrlPolicy`

**final class** · namespace `Renesans\Webhooks`

- Реализует: `Renesans\Webhooks\WebhookAddressPolicyInterface`, `Renesans\Webhooks\WebhookUrlPolicyInterface`

**Methods**

- `public function __construct(bool $allowPrivate = false, array $allowedHosts = [], bool $resolveDns = true, ?callable $dnsResolver = null, ?string $dnsNameserver = null)`
- `public function allowsPrivate(): bool`
- `public function assertAllowed(string $url): void`
- `public function isAddressAllowed(string $ip): bool`
- `public function isAllowed(string $url): bool`
- `public function resolvesDns(): bool`

## `Renesans\Webhooks\WebhookAddressFilteringHttpClientInterface`

**interface** · namespace `Renesans\Webhooks`

- Расширяет интерфейсы: `Psr\Http\Client\ClientInterface`, `Renesans\Webhooks\SafeWebhookHttpClientInterface`

**Methods**

- `public function withAddressFilter(callable $filter): Psr\Http\Client\ClientInterface`

## `Renesans\Webhooks\WebhookAddressPolicyInterface`

**interface** · namespace `Renesans\Webhooks`

Optional extension of WebhookUrlPolicyInterface for connection-time IP validation (DNS rebinding protection / IP pinning).

**Methods**

- `public function isAddressAllowed(string $ip): bool` — Returns true when the resolved IP literal is allowed as a webhook target.

## `Renesans\Webhooks\WebhookConsumerVerifier`

**final class** · namespace `Renesans\Webhooks`

**Methods**

- `public function __construct(Renesans\Webhooks\WebhookSecret|array $secrets, Renesans\Webhooks\WebhookSigner $signer = new \Renesans\Webhooks\WebhookSigner(...), int $tolerance = Renesans\Webhooks\WebhookSigner::DEFAULT_TOLERANCE, ?callable $clock = null, ?Renesans\Webhooks\WebhookReplayStoreInterface $replayStore = null, bool $allowInMemoryReplayStore = false)`
- `public function verify(string $rawBody, array $headers, ?int $now = null): bool`
- `public function verifyOrFail(string $rawBody, array $headers, ?int $now = null): void`

## `Renesans\Webhooks\WebhookDeliveryJob`

**final readonly class** · namespace `Renesans\Webhooks`

**Cases / Constants**

- `public const string HANDLER = 'webhooks.deliver'`

**Properties**

- `public readonly int $createdAt`
- `public readonly int $maxAttempts`
- `public readonly string $deliveryId`
- `public readonly string $endpointId`
- `public readonly string $event`
- `public readonly string $payload`
- `public readonly string $webhookId`

**Methods**

- `public function __construct(string $deliveryId, string $webhookId, string $endpointId, string $event, string $payload, int $maxAttempts, int $createdAt)`
- `public static function fromArray(array $data): Renesans\Webhooks\WebhookDeliveryJob`
- `public function handle(Renesans\Webhooks\WebhookDispatcher $dispatcher): Renesans\Webhooks\DeliveryResult`
- `public function toArray(): array`

## `Renesans\Webhooks\WebhookDeliveryJobHandler`

**final class** · namespace `Renesans\Webhooks`

Queue-agnostic handler for WebhookDeliveryJob::HANDLER payloads. Register it as a handler in renesans/queue (or any other queue) without adding a hard dependency on a specific queue implementation.

**Methods**

- `public function __construct(Renesans\Webhooks\WebhookDispatcher $dispatcher)`
- `public function __invoke(array $payload, mixed ...$context): Renesans\Webhooks\DeliveryResult`
- `public function handle(array $payload): Renesans\Webhooks\DeliveryResult`

## `Renesans\Webhooks\WebhookDeliveryPolicy`

**final readonly class** · namespace `Renesans\Webhooks`

**Properties**

- `public readonly bool $disableEndpointOnGone`
- `public readonly float $jitterRatio`
- `public readonly float $multiplier`
- `public readonly float $timeoutSeconds`
- `public readonly int $baseDelaySeconds`
- `public readonly int $maxAttempts`
- `public readonly int $maxDelaySeconds`
- `public readonly int $maxResponseBytes`
- `public readonly int $responseSnippetBytes`
- `public readonly string $userAgent`

**Methods**

- `public function __construct(int $maxAttempts = 4, int $baseDelaySeconds = 5, int $maxDelaySeconds = 3600, float $multiplier = 2.0, float $jitterRatio = 0.2, float $timeoutSeconds = 10.0, int $maxResponseBytes = 65536, int $responseSnippetBytes = 512, bool $disableEndpointOnGone = true, string $userAgent = 'Renesans Webhooks/0.1')`
- `public function delayForAttempt(int $attempt, ?callable $random = null): int` — Exponential backoff with symmetric proportional jitter, capped at maxDelaySeconds.
- `public static function fromArray(array $config): Renesans\Webhooks\WebhookDeliveryPolicy`

## `Renesans\Webhooks\WebhookDeliveryRecord`

**final readonly class** · namespace `Renesans\Webhooks`

**Properties**

- `public readonly ?int $lastStatusCode`
- `public readonly ?string $lastError`
- `public readonly ?string $lastResponseSnippet`
- `public readonly bool $terminal`
- `public readonly int $attempts`
- `public readonly int $createdAt`
- `public readonly int $maxAttempts`
- `public readonly int $nextAttemptAt`
- `public readonly int $updatedAt`
- `public readonly string $deliveryId`
- `public readonly string $endpointId`
- `public readonly string $event`
- `public readonly string $payload`
- `public readonly string $webhookId`

**Methods**

- `public function __construct(string $deliveryId, string $webhookId, string $endpointId, string $event, string $payload, int $attempts, int $maxAttempts, int $nextAttemptAt, ?int $lastStatusCode, ?string $lastError, bool $terminal, int $createdAt, int $updatedAt, ?string $lastResponseSnippet = null)`
- `public static function fromArray(array $data): Renesans\Webhooks\WebhookDeliveryRecord`
- `public function isDue(int $now): bool`
- `public function toArray(): array`
- `public function withAttempt(int $attempts, int $nextAttemptAt, ?int $lastStatusCode, ?string $lastError, bool $terminal, int $updatedAt, ?string $lastResponseSnippet = null): Renesans\Webhooks\WebhookDeliveryRecord`

## `Renesans\Webhooks\WebhookDeliveryStoreInterface`

**interface** · namespace `Renesans\Webhooks`

**Methods**

- `public function count(): int`
- `public function deleteFailed(string $deliveryId): bool`
- `public function find(string $deliveryId): ?Renesans\Webhooks\WebhookDeliveryRecord`
- `public function listDue(int $now, ?int $limit = null): array` — Non-terminal deliveries whose nextAttemptAt is due at $now.
- `public function listFailed(?int $limit = null): array` — All recorded failed deliveries (including terminal/exhausted ones), ordered by nextAttemptAt, createdAt and deliveryId.
- `public function save(Renesans\Webhooks\WebhookDeliveryRecord $record): void` — Upserts by deliveryId (idempotent for failed/DLQ records).

## `Renesans\Webhooks\WebhookDispatcher`

**final class** · namespace `Renesans\Webhooks`

**Methods**

- `public function __construct(Renesans\Webhooks\WebhookStoreInterface $store, Renesans\Webhooks\WebhookDeliveryStoreInterface $deliveryStore, Psr\Http\Client\ClientInterface $httpClient, ?Renesans\Webhooks\WebhookDeliveryPolicy $policy = null, ?Renesans\Webhooks\WebhookSigner $signer = null, ?Renesans\Webhooks\WebhookUrlPolicyInterface $urlPolicy = null, ?callable $clock = null, ?callable $sleeper = null, bool $allowUnsafeRedirectingClient = false)`
- `public function deleteFailed(string $deliveryId): bool`
- `public function deliverJob(Renesans\Webhooks\WebhookDeliveryJob $job): Renesans\Webhooks\DeliveryResult` — Processes a queued delivery job, continuing its retry budget and persisting dead-letter state on failure. Terminal records are not re-sent.
- `public function dispatch(string $event, array $data = [], array $options = []): array` — Synchronously delivers an event to all matching enabled endpoints with retries and dead-letter persistence for failed deliveries. Options: \`webhookId\` (explicit event webhook id), \`deliveryId\` (base delivery id; when several endpoints match, \`:&lt;endpointId&gt;\` is appended), \`maxAttempts\` (1-20).
- `public function enqueue(Renesans\Webhooks\WebhookQueueInterface $queue, string $event, array $data = [], array $options = []): array` — Enqueues one delivery job per matching endpoint without performing HTTP requests.
- `public function listFailed(?int $limit = null): array`
- `public function retryFailed(?int $now = null, ?int $limit = null): array` — Performs one retry attempt for each due dead-letter record.

## `Renesans\Webhooks\WebhookEndpoint`

**final readonly class** · namespace `Renesans\Webhooks`

**Properties**

- `public readonly ?string $description`
- `public readonly Renesans\Webhooks\WebhookSecret $secret`
- `public readonly array $events`
- `public readonly array $headers`
- `public readonly bool $enabled`
- `public readonly int $createdAt`
- `public readonly int $updatedAt`
- `public readonly string $id`
- `public readonly string $url`

**Methods**

- `public function __construct(string $id, string $url, Renesans\Webhooks\WebhookSecret $secret, array $events, bool $enabled = true, array $headers = [], ?string $description = null, int $createdAt = 0, int $updatedAt = 0)`
- `public static function fromArray(array $data): Renesans\Webhooks\WebhookEndpoint`
- `public function isEnabled(): bool`
- `public function matchesEvent(string $event): bool`
- `public static function normalizeUrl(string $url): string`
- `public function toArray(bool $withSecret = false): array` — Public representation; the secret is included only when explicitly requested for persistence.
- `public function withDescription(?string $description, ?int $updatedAt = null): Renesans\Webhooks\WebhookEndpoint`
- `public function withEnabled(bool $enabled, ?int $updatedAt = null): Renesans\Webhooks\WebhookEndpoint`
- `public function withEvents(array $events, ?int $updatedAt = null): Renesans\Webhooks\WebhookEndpoint`
- `public function withHeaders(array $headers, ?int $updatedAt = null): Renesans\Webhooks\WebhookEndpoint`
- `public function withSecret(Renesans\Webhooks\WebhookSecret $secret, ?int $updatedAt = null): Renesans\Webhooks\WebhookEndpoint`
- `public function withUrl(string $url, ?int $updatedAt = null): Renesans\Webhooks\WebhookEndpoint`

## `Renesans\Webhooks\WebhookEventBridge`

**final class** · namespace `Renesans\Webhooks`

Adapter for dispatching Renesans\\Events (or any object event) to webhook subscribers without a hard dependency on the events package.

**Methods**

- `public function __construct(Renesans\Webhooks\WebhookDispatcher $dispatcher, ?callable $extractor = null)`
- `public function __invoke(object $event, array $options = []): array`
- `public function dispatchForEvent(string $event, array $data = [], array $options = []): array`

## `Renesans\Webhooks\WebhookEventMatcher`

**final class** · namespace `Renesans\Webhooks`

**Methods**

- `public static function assertValidEventName(string $event): void`
- `public static function assertValidPattern(string $pattern): void`
- `public static function matches(string $pattern, string $event): bool`
- `public static function matchesAny(array $patterns, string $event): bool`

## `Renesans\Webhooks\WebhookId`

**final class** · namespace `Renesans\Webhooks`

**Methods**

- `public static function assertValid(string $id, string $label = 'Webhook identifier'): void`
- `public static function generate(): string`
- `public static function isValid(string $id): bool`

## `Renesans\Webhooks\WebhookQueueInterface`

**interface** · namespace `Renesans\Webhooks`

**Methods**

- `public function push(Renesans\Webhooks\WebhookDeliveryJob $job, int $delaySeconds = 0): string` — Enqueues a delivery job; returns the queue message id. Implementations should be idempotent by deliveryId.

## `Renesans\Webhooks\WebhookReplayStoreInterface`

**interface** · namespace `Renesans\Webhooks`

Replay/idempotency guard for incoming webhook deliveries. Implementations must atomically record the first occurrence of a webhook id within the TTL window and return false for duplicate deliveries. For multi-worker deployments use a shared backend (Redis SET NX EX, database unique constraint, etc.) instead of InMemoryWebhookReplayStore.

**Methods**

- `public function remember(string $webhookId, int $now, int $ttlSeconds): bool` — Records the webhook id and returns true when it was not seen before, or false when it is a replay within the TTL window.

## `Renesans\Webhooks\WebhookSecret`

**final class** · namespace `Renesans\Webhooks`

**Cases / Constants**

- `public const int GENERATED_BYTES = 32`
- `public const int MIN_LENGTH = 32`

**Methods**

- `public function __construct(string $secret)`
- `public function __debugInfo(): array`
- `public function equals(Renesans\Webhooks\WebhookSecret $other): bool`
- `public static function fromMixed(mixed $value): Renesans\Webhooks\WebhookSecret`
- `public static function generate(): Renesans\Webhooks\WebhookSecret`
- `public function redacted(): string`
- `public function reveal(): string`

## `Renesans\Webhooks\WebhookSigner`

**final class** · namespace `Renesans\Webhooks`

**Cases / Constants**

- `public const int DEFAULT_TOLERANCE = 300`
- `public const string HEADER_ID = 'X-Webhook-Id'`
- `public const string HEADER_SIGNATURE = 'X-Webhook-Signature'`
- `public const string HEADER_TIMESTAMP = 'X-Webhook-Timestamp'`
- `public const string SIGNATURE_VERSION = 'v1'`

**Methods**

- `public function __construct(bool $allowLegacySignatures = false)`
- `public function headers(Renesans\Webhooks\WebhookSecret $secret, string $webhookId, string $payload, int $timestamp): array`
- `public function sign(Renesans\Webhooks\WebhookSecret $secret, string $webhookId, string $payload, int $timestamp): string`
- `public function signature(Renesans\Webhooks\WebhookSecret|array $secrets, string $webhookId, string $payload, int $timestamp): string` — Produces a space-delimited header value with one v1 signature per secret, allowing a receiver to accept both the current and a rotated secret.
- `public function verify(Renesans\Webhooks\WebhookSecret|array $secrets, string $webhookId, string $payload, string $timestamp, string $signatureHeader, int $now, int $tolerance = self::DEFAULT_TOLERANCE): bool`

## `Renesans\Webhooks\WebhookStoreInterface`

**interface** · namespace `Renesans\Webhooks`

**Methods**

- `public function delete(string $id): bool`
- `public function find(string $id): ?Renesans\Webhooks\WebhookEndpoint`
- `public function list(): array`
- `public function listByEvent(string $event): array` — Returns enabled endpoints whose patterns match the event.
- `public function save(Renesans\Webhooks\WebhookEndpoint $endpoint): void`

## `Renesans\Webhooks\WebhookUrlPolicyInterface`

**interface** · namespace `Renesans\Webhooks`

**Methods**

- `public function assertAllowed(string $url): void`
- `public function isAllowed(string $url): bool`

