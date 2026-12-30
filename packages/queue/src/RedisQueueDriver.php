<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;
use JsonException;
use Renesans\Queue\Exception\QueueDriverException;
use Renesans\Redis\Exception\CommandException;
use Renesans\Redis\RedisClient;

final class RedisQueueDriver implements QueueDriverInterface, FailedJobRetryInterface, QueueLeaseRenewalInterface
{
    private const string PUSH_SCRIPT = <<<'LUA'
local jobKey = KEYS[1]
local readyKey = KEYS[2]
local delayedKey = KEYS[3]
local uniqueKey = KEYS[4]
local data = ARGV[1]
local availableAt = tonumber(ARGV[2])
local now = tonumber(ARGV[3])
local ttl = tonumber(ARGV[4])
local id = ARGV[5]
local uniqueId = ARGV[6]
local jobPrefix = ARGV[7]
if uniqueId ~= '' then
  local existing = redis.call('GET', uniqueKey)
  if existing and redis.call('EXISTS', jobPrefix .. existing) == 1 then
    return existing
  end
  redis.call('SET', uniqueKey, id)
end
if ttl > 0 then
  redis.call('SET', jobKey, data, 'EX', ttl)
else
  redis.call('SET', jobKey, data)
end
if availableAt <= now then
  redis.call('RPUSH', readyKey, id)
else
  redis.call('ZADD', delayedKey, availableAt, id)
end
return id
LUA;

    private const string RESERVE_SCRIPT = <<<'LUA'
local readyKey = KEYS[1]
local delayedKey = KEYS[2]
local reservedKey = KEYS[3]
local failedKey = KEYS[4]
local jobPrefix = ARGV[1]
local now = tonumber(ARGV[2])
local visibility = tonumber(ARGV[3])
local token = ARGV[4]
local ttl = tonumber(ARGV[5])
local queueName = ARGV[6]
local call = redis.call
local decode = cjson.decode
local encode = cjson.encode

local function deadLetter(id, exceptionClass, exceptionMessage)
  local failed = {
    id = id,
    queue = queueName,
    jobClass = 'unknown',
    payload = {},
    attempts = 0,
    maxAttempts = 1,
    failedAt = now,
    exceptionClass = exceptionClass,
    exceptionMessage = exceptionMessage,
    createdAt = 0
  }
  call('RPUSH', failedKey, encode(failed))
end

local function pushReady(id)
  if call('EXISTS', jobPrefix .. id) == 1 then
    call('RPUSH', readyKey, id)
  else
    deadLetter(id, 'ExpiredJobException', 'Job payload expired before processing')
  end
end

local due = call('ZRANGEBYSCORE', delayedKey, '-inf', now)
for _, id in ipairs(due) do
  call('ZREM', delayedKey, id)
  pushReady(id)
end

local expired = call('ZRANGEBYSCORE', reservedKey, '-inf', now)
for _, id in ipairs(expired) do
  call('ZREM', reservedKey, id)
  pushReady(id)
end

while true do
  local id = call('LPOP', readyKey)
  if not id then
    return nil
  end
  local key = jobPrefix .. id
  local raw = call('GET', key)
  if raw then
    local ok, data = pcall(decode, raw)
    if (not ok) or type(data) ~= 'table' or type(data['id']) ~= 'string' or type(data['jobClass']) ~= 'string' then
      call('DEL', key)
      deadLetter(id, 'CorruptJobException', 'Unable to decode queue message payload')
    else
      data['attempts'] = (tonumber(data['attempts']) or 0) + 1
      data['reservationToken'] = token
      local encoded = encode(data)
      if ttl > 0 then
        call('SET', key, encoded, 'EX', ttl)
      else
        call('SET', key, encoded)
      end
      call('ZADD', reservedKey, now + visibility, id)
      return encoded
    end
  else
    deadLetter(id, 'ExpiredJobException', 'Job payload expired before processing')
  end
end
LUA;

    private const string ACK_SCRIPT = <<<'LUA'
local jobKey = KEYS[1]
local reservedKey = KEYS[2]
local token = ARGV[1]
local id = ARGV[2]
local uniqueKey = ARGV[3]
local raw = redis.call('GET', jobKey)
if not raw then
  redis.call('ZREM', reservedKey, id)
  return 1
end
local ok, data = pcall(cjson.decode, raw)
if not ok or type(data) ~= 'table' then
  return -1
end
local current = data['reservationToken']
if not current or current == cjson.null or current ~= token then
  return -1
end
redis.call('ZREM', reservedKey, id)
redis.call('DEL', jobKey)
if uniqueKey ~= '' then
  redis.call('DEL', uniqueKey)
end
return 1
LUA;

    private const string RELEASE_SCRIPT = <<<'LUA'
local jobKey = KEYS[1]
local delayedKey = KEYS[2]
local readyKey = KEYS[3]
local reservedKey = KEYS[4]
local token = ARGV[1]
local id = ARGV[2]
local delay = tonumber(ARGV[3])
local availableAt = tonumber(ARGV[4])
local ttl = tonumber(ARGV[5])
local call = redis.call
local raw = call('GET', jobKey)
if not raw then
  return -1
end
local ok, data = pcall(cjson.decode, raw)
if not ok or type(data) ~= 'table' then
  return -1
end
local current = data['reservationToken']
if not current or current == cjson.null or current ~= token then
  return -1
end
data['reservationToken'] = cjson.null
data['availableAt'] = availableAt
local encoded = cjson.encode(data)
if ttl > 0 then
  call('SET', jobKey, encoded, 'EX', ttl)
else
  call('SET', jobKey, encoded)
end
call('ZREM', reservedKey, id)
if delay > 0 then
  call('ZADD', delayedKey, availableAt, id)
else
  call('RPUSH', readyKey, id)
end
return 1
LUA;

    private const string RENEW_SCRIPT = <<<'LUA'
local jobKey = KEYS[1]
local reservedKey = KEYS[2]
local token = ARGV[1]
local id = ARGV[2]
local reservedUntil = tonumber(ARGV[3])
local ttl = tonumber(ARGV[4])
local raw = redis.call('GET', jobKey)
if not raw then
  return -1
end
local ok, data = pcall(cjson.decode, raw)
if not ok or type(data) ~= 'table' then
  return -1
end
local current = data['reservationToken']
if not current or current == cjson.null or current ~= token then
  return -1
end
local score = redis.call('ZSCORE', reservedKey, id)
if not score then
  return -1
end
redis.call('ZADD', reservedKey, reservedUntil, id)
if ttl > 0 then
  redis.call('EXPIRE', jobKey, ttl)
end
return 1
LUA;

    private const string FAIL_SCRIPT = <<<'LUA'
local jobKey = KEYS[1]
local reservedKey = KEYS[2]
local failedKey = KEYS[3]
local token = ARGV[1]
local id = ARGV[2]
local failedJson = ARGV[3]
local uniqueKey = ARGV[4]
local raw = redis.call('GET', jobKey)
if not raw then
  return -1
end
local ok, data = pcall(cjson.decode, raw)
if not ok or type(data) ~= 'table' then
  return -1
end
local current = data['reservationToken']
if not current or current == cjson.null or current ~= token then
  return -1
end
redis.call('ZREM', reservedKey, id)
redis.call('DEL', jobKey)
if uniqueKey ~= '' then
  redis.call('DEL', uniqueKey)
end
redis.call('RPUSH', failedKey, failedJson)
return 1
LUA;

    private const string DELETE_SCRIPT = <<<'LUA'
local jobKey = KEYS[1]
local delayedKey = KEYS[2]
local reservedKey = KEYS[3]
local readyKey = KEYS[4]
local token = ARGV[1]
local id = ARGV[2]
local uniqueKey = ARGV[3]
local raw = redis.call('GET', jobKey)
if raw and token ~= '' then
  local ok, data = pcall(cjson.decode, raw)
  if not ok or type(data) ~= 'table' then
    return -1
  end
  local current = data['reservationToken']
  if current and current ~= cjson.null and current ~= token then
    return -1
  end
end
redis.call('ZREM', reservedKey, id)
redis.call('ZREM', delayedKey, id)
redis.call('LREM', readyKey, 0, id)
redis.call('DEL', jobKey)
if uniqueKey ~= '' then
  redis.call('DEL', uniqueKey)
end
return 1
LUA;

    private const string CLEAR_SCRIPT = <<<'LUA'
local readyKey = KEYS[1]
local delayedKey = KEYS[2]
local reservedKey = KEYS[3]
local jobPrefix = ARGV[1]
local ids = {}
local ready = redis.call('LRANGE', readyKey, 0, -1)
for _, id in ipairs(ready) do
  ids[id] = true
end
local delayed = redis.call('ZRANGE', delayedKey, 0, -1)
for _, id in ipairs(delayed) do
  ids[id] = true
end
local reserved = redis.call('ZRANGE', reservedKey, 0, -1)
for _, id in ipairs(reserved) do
  ids[id] = true
end
local removed = 0
for id, _ in pairs(ids) do
  removed = removed + redis.call('DEL', jobPrefix .. id)
end
redis.call('DEL', readyKey, delayedKey, reservedKey)
return removed
LUA;

    private const string SIZE_SCRIPT = 'return redis.call("LLEN", KEYS[1]) + redis.call("ZCARD", KEYS[2]) + redis.call("ZCARD", KEYS[3])';

    private const string PURGE_FAILED_SCRIPT = 'local count = redis.call("LLEN", KEYS[1]) redis.call("DEL", KEYS[1]) return count';

    private const string RETRY_FAILED_SCRIPT = <<<'LUA'
local removed = redis.call('LREM', KEYS[1], 1, ARGV[1])
if removed ~= 1 then
  return 0
end
local ttl = tonumber(ARGV[4])
if ttl > 0 then
  redis.call('SET', KEYS[2], ARGV[2], 'EX', ttl)
else
  redis.call('SET', KEYS[2], ARGV[2])
end
redis.call('RPUSH', KEYS[3], ARGV[3])
return 1
LUA;

    private readonly QueueOptions $options;

    private readonly JobSerializerInterface $serializer;

    private readonly string $jobPrefix;

    /**
     * @var array<string, array{string, string, string}>
     */
    private array $queueKeys = [];

    /**
     * @var array<string, string>
     */
    private array $failedKeys = [];

    public function __construct(
        private readonly RedisClient $client,
        ?QueueOptions $options = null,
        private readonly string $prefix = 'renesans:queue:',
        private readonly ?int $payloadTtlSeconds = null,
        ?JobSerializerInterface $serializer = null,
    ) {
        if ($this->prefix === '') {
            throw new InvalidArgumentException('Redis queue prefix must not be empty');
        }

        if ($this->payloadTtlSeconds !== null && $this->payloadTtlSeconds < 1) {
            throw new InvalidArgumentException('Redis queue payload TTL must be a positive number of seconds');
        }

        $this->options = $options ?? new QueueOptions();
        $this->serializer = $serializer ?? new DefaultJobSerializer();
        $this->jobPrefix = $this->prefix . 'job:';
    }

    public function push(QueueMessage $message): string
    {
        $stored = $message->reservationToken === null ? $message : $message->withReservationToken(null);
        $now = $stored->createdAt > 0 ? $stored->createdAt : time();
        $keys = $this->keysFor($stored->queue);
        $uniqueKey = $stored->uniqueId === null || $stored->uniqueId === ''
            ? $this->jobPrefix . $stored->id
            : $this->uniqueKey($stored->queue, $stored->uniqueId);
        $result = $this->evalScript(
            self::PUSH_SCRIPT,
            [
                $this->jobPrefix . $stored->id,
                $keys[0],
                $keys[1],
                $uniqueKey,
            ],
            [
                $this->serializer->encode($stored),
                $stored->availableAt <= 0 ? $now : $stored->availableAt,
                $now,
                $this->ttl(),
                $stored->id,
                $stored->uniqueId ?? '',
                $this->jobPrefix,
            ],
        );

        return is_string($result) && $result !== '' ? $result : $stored->id;
    }

    public function reserve(string $queue, int $now, int $visibilityTimeout): ?ReservedJob
    {
        $this->assertQueue($queue);

        if ($visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be at least 1 second');
        }

        $token = bin2hex(random_bytes(16));
        $keys = $this->keysFor($queue);
        $raw = $this->evalScript(
            self::RESERVE_SCRIPT,
            [$keys[0], $keys[1], $keys[2], $this->failedKey($queue)],
            [
                $this->jobPrefix,
                $now,
                $visibilityTimeout,
                $token,
                $this->ttl(),
                $queue,
            ],
        );

        if ($raw === null) {
            return null;
        }

        if (!is_string($raw)) {
            throw new QueueDriverException('Unexpected Redis reserve response');
        }

        $message = $this->decodeMessage($raw);

        return new ReservedJob($message, $token, $now + $visibilityTimeout, $message->attempts);
    }

    public function ack(QueueMessage $message): void
    {
        $token = $this->requireToken($message);
        $keys = $this->keysFor($message->queue);
        $result = (int) $this->evalScript(
            self::ACK_SCRIPT,
            [$this->jobPrefix . $message->id, $keys[2]],
            [$token, $message->id, $this->messageUniqueKey($message)],
        );

        if ($result !== 1) {
            throw new QueueDriverException(sprintf('Reservation token mismatch for job "%s"', $message->id));
        }
    }

    public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
    {
        if ($visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be at least 1 second');
        }

        $token = $this->requireToken($message);
        $until = $now + $visibilityTimeout;
        $keys = $this->keysFor($message->queue);
        $result = (int) $this->evalScript(
            self::RENEW_SCRIPT,
            [$this->jobPrefix . $message->id, $keys[2]],
            [$token, $message->id, $until, $this->ttl()],
        );

        if ($result !== 1) {
            throw new QueueDriverException(sprintf(
                'Unable to renew job "%s": reservation is missing or token mismatch',
                $message->id,
            ));
        }

        return $until;
    }

    public function release(QueueMessage $message, int $delaySeconds, int $now): void
    {
        if ($delaySeconds < 0) {
            throw new InvalidArgumentException('Release delay must not be negative');
        }

        $token = $this->requireToken($message);
        $availableAt = $now + $delaySeconds;
        $keys = $this->keysFor($message->queue);
        $result = (int) $this->evalScript(
            self::RELEASE_SCRIPT,
            [
                $this->jobPrefix . $message->id,
                $keys[1],
                $keys[0],
                $keys[2],
            ],
            [$token, $message->id, $delaySeconds, $availableAt, $this->ttl()],
        );

        if ($result !== 1) {
            throw new QueueDriverException(sprintf('Unable to release job "%s": reservation is missing or token mismatch', $message->id));
        }
    }

    public function fail(
        QueueMessage $message,
        int $now,
        ?string $errorClass = null,
        ?string $errorMessage = null,
    ): void {
        $token = $this->requireToken($message);
        $failedJob = FailedJob::fromMessage($message, $now, $errorClass, $errorMessage);
        $encoded = $this->encodeFailedJob($failedJob);
        $keys = $this->keysFor($message->queue);
        $result = (int) $this->evalScript(
            self::FAIL_SCRIPT,
            [
                $this->jobPrefix . $message->id,
                $keys[2],
                $this->failedKey($message->queue),
            ],
            [$token, $message->id, $encoded, $this->messageUniqueKey($message)],
        );

        if ($result !== 1) {
            throw new QueueDriverException(sprintf('Unable to fail job "%s": reservation token mismatch', $message->id));
        }
    }

    public function delete(QueueMessage $message): void
    {
        $keys = $this->keysFor($message->queue);
        $result = (int) $this->evalScript(
            self::DELETE_SCRIPT,
            [
                $this->jobPrefix . $message->id,
                $keys[1],
                $keys[2],
                $keys[0],
            ],
            [$message->reservationToken ?? '', $message->id, $this->messageUniqueKey($message)],
        );

        if ($result !== 1) {
            throw new QueueDriverException(sprintf('Reservation token mismatch for job "%s"', $message->id));
        }
    }

    public function size(string $queue): int
    {
        $this->assertQueue($queue);
        $keys = $this->keysFor($queue);

        return (int) $this->evalScript(
            self::SIZE_SCRIPT,
            [$keys[0], $keys[1], $keys[2]],
        );
    }

    public function clear(string $queue): void
    {
        $this->assertQueue($queue);
        $keys = $this->keysFor($queue);
        $this->evalScript(
            self::CLEAR_SCRIPT,
            [$keys[0], $keys[1], $keys[2]],
            [$this->jobPrefix],
        );
    }

    public function failedJobs(string $queue, ?int $limit = null): array
    {
        if ($limit !== null && $limit < 0) {
            throw new InvalidArgumentException('Limit must not be negative');
        }

        if ($limit === 0) {
            return [];
        }

        $stop = $limit === null ? -1 : $limit - 1;
        $rawItems = $this->client->lrange($this->failedKey($queue), 0, $stop);
        $jobs = [];

        foreach ($rawItems as $raw) {
            $jobs[] = $this->decodeFailedJob($raw);
        }

        return $jobs;
    }

    public function purgeFailed(string $queue): int
    {
        $key = $this->failedKey($queue);

        return (int) $this->evalScript(self::PURGE_FAILED_SCRIPT, [$key], []);
    }

    public function retryFailed(string $queue, ?string $id = null): int
    {
        if ($id !== null && trim($id) === '') {
            throw new InvalidArgumentException('Failed job id must not be empty');
        }

        $failedKey = $this->failedKey($queue);
        $rawItems = $this->client->lrange($failedKey, 0, -1);
        $retried = 0;

        foreach ($rawItems as $raw) {
            $failedJob = $this->decodeFailedJob($raw);

            if ($id !== null && $failedJob->id !== $id) {
                continue;
            }

            $targetQueue = $this->options->originalQueue($failedJob->queue);
            $now = $failedJob->failedAt > 0 ? $failedJob->failedAt : time();
            $message = new QueueMessage(
                id: $failedJob->id,
                queue: $targetQueue,
                jobClass: $failedJob->jobClass,
                payload: $failedJob->payload,
                attempts: 0,
                maxAttempts: $failedJob->maxAttempts,
                availableAt: $now,
                createdAt: $failedJob->createdAt > 0 ? $failedJob->createdAt : $now,
            );
            $readyKey = $this->keysFor($targetQueue)[0];
            $result = (int) $this->evalScript(
                self::RETRY_FAILED_SCRIPT,
                [$failedKey, $this->jobPrefix . $message->id, $readyKey],
                [$raw, $this->serializer->encode($message), $message->id, $this->ttl()],
            );

            if ($result === 1) {
                $retried++;
            }
        }

        return $retried;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function jobKey(string $id): string
    {
        return $this->jobPrefix . $id;
    }

    public function readyKey(string $queue): string
    {
        return $this->keysFor($queue)[0];
    }

    public function delayedKey(string $queue): string
    {
        return $this->keysFor($queue)[1];
    }

    public function reservedKey(string $queue): string
    {
        return $this->keysFor($queue)[2];
    }

    public function failedKey(string $queue): string
    {
        if (isset($this->failedKeys[$queue])) {
            return $this->failedKeys[$queue];
        }

        $original = $this->options->originalQueue($queue);

        return $this->failedKeys[$queue] = $this->prefix . 'failed:' . $this->options->deadLetterQueue($original);
    }

    /**
     * @return array{string, string, string}
     */
    private function keysFor(string $queue): array
    {
        return $this->queueKeys[$queue] ??= [
            $this->prefix . 'queue:' . $queue . ':ready',
            $this->prefix . 'queue:' . $queue . ':delayed',
            $this->prefix . 'queue:' . $queue . ':reserved',
        ];
    }

    /**
     * @param list<string> $keys
     * @param list<mixed> $args
     */
    private function evalScript(string $script, array $keys, array $args = []): mixed
    {
        try {
            return $this->client->command('EVALSHA', sha1($script), count($keys), ...$keys, ...$args);
        } catch (CommandException $error) {
            if ($error->errorType !== 'NOSCRIPT') {
                throw $error;
            }

            return $this->client->eval($script, $keys, $args);
        }
    }

    private function ttl(): int
    {
        return $this->payloadTtlSeconds ?? 0;
    }

    private function uniqueKey(string $queue, string $uniqueId): string
    {
        return $this->prefix . 'unique:' . hash('sha256', $queue . "\0" . $uniqueId);
    }

    private function messageUniqueKey(QueueMessage $message): string
    {
        if ($message->uniqueId === null || $message->uniqueId === '') {
            return '';
        }

        return $this->uniqueKey($message->queue, $message->uniqueId);
    }

    private function assertQueue(string $queue): void
    {
        if (trim($queue) === '') {
            throw new InvalidArgumentException('Queue name must not be empty');
        }
    }

    private function requireToken(QueueMessage $message): string
    {
        if ($message->reservationToken === null || $message->reservationToken === '') {
            throw new QueueDriverException(sprintf('Job "%s" does not have a reservation token', $message->id));
        }

        return $message->reservationToken;
    }

    private function decodeMessage(string $raw): QueueMessage
    {
        try {
            return $this->serializer->decode($raw);
        } catch (\Throwable $error) {
            throw new QueueDriverException('Unable to decode Redis queue message: ' . $error->getMessage(), 0, $error);
        }
    }

    private function encodeFailedJob(FailedJob $failedJob): string
    {
        try {
            return json_encode(
                $failedJob,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $error) {
            throw new QueueDriverException('Unable to encode failed job: ' . $error->getMessage(), 0, $error);
        }
    }

    private function decodeFailedJob(string $raw): FailedJob
    {
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new QueueDriverException('Unable to decode failed job JSON: ' . $error->getMessage(), 0, $error);
        }

        if (!is_array($data)) {
            throw new QueueDriverException('Failed job JSON must decode to an object');
        }

        /** @var array<string, mixed> $data */
        return FailedJob::fromArray($data);
    }
}
