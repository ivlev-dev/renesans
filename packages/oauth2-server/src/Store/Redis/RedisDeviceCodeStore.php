<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store\Redis;

use Closure;
use InvalidArgumentException;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Store\DeviceCodeStoreInterface;
use Renesans\OAuth2\Server\Store\StoreException;
use Renesans\Redis\RedisClient;

final class RedisDeviceCodeStore extends AbstractRedisStore implements DeviceCodeStoreInterface
{
    private const string SAVE_SCRIPT = <<<'LUA'
local old = redis.call('GET', KEYS[1])
if old then
    local ok, decoded = pcall(cjson.decode, old)
    if ok and type(decoded) == 'table' then
        local oldStatus = decoded['status']
        if type(oldStatus) == 'string' and oldStatus ~= 'pending' then
            if ARGV[6] ~= 'pending' then
                return 0
            end
            return 2
        end
        if type(decoded['userCode']) == 'string' and decoded['userCode'] ~= ARGV[3] then
            redis.call('DEL', ARGV[5] .. decoded['userCode'])
        end
    end
end
redis.call('SETEX', KEYS[1], ARGV[1], ARGV[2])
redis.call('SETEX', KEYS[2], ARGV[1], ARGV[4])
return 1
LUA;

    private const string CONSUME_SCRIPT = <<<'LUA'
local data = redis.call('GET', KEYS[1])
if not data then
    return false
end
local ok, decoded = pcall(cjson.decode, data)
if not ok or type(decoded) ~= 'table' then
    redis.call('DEL', KEYS[1])
    return false
end
if decoded['status'] ~= 'approved' then
    return false
end
if type(decoded['userCode']) == 'string' and decoded['userCode'] ~= '' then
    redis.call('DEL', KEYS[1], ARGV[1] .. decoded['userCode'])
else
    redis.call('DEL', KEYS[1])
end
return data
LUA;

    private readonly string $devicePrefix;

    private readonly string $deviceUserPrefix;

    public function __construct(
        RedisClient $redis,
        string $prefix = 'renesans:oauth2:',
        ?Closure $clock = null,
    ) {
        parent::__construct($redis, $prefix, $clock);
        $this->devicePrefix = $prefix . 'device:';
        $this->deviceUserPrefix = $prefix . 'device_user:';
    }

    public function save(DeviceAuthorization $authorization): void
    {
        if ($authorization->deviceCodeHash === '') {
            throw new InvalidArgumentException('Device code hash must not be empty');
        }

        if ($authorization->userCode === '') {
            throw new InvalidArgumentException('User code must not be empty');
        }

        $ttl = $authorization->expiresAt - $this->now();

        if ($ttl <= 0) {
            $this->deleteByDeviceCodeHash($authorization->deviceCodeHash);

            return;
        }

        $key = $this->devicePrefix . $authorization->deviceCodeHash;
        $userKey = $this->deviceUserPrefix . $authorization->userCode;
        $status = $authorization->status();
        $payload = Payload::encode([
            'deviceCodeHash' => $authorization->deviceCodeHash,
            'userCode' => $authorization->userCode,
            'clientId' => $authorization->clientId,
            'scopes' => $authorization->scopes->toArray(),
            'expiresAt' => $authorization->expiresAt,
            'createdAt' => $authorization->createdAt,
            'status' => $status,
            'userId' => $authorization->userId(),
            'approvedScopes' => $status === DeviceAuthorization::STATUS_APPROVED
                ? $authorization->approvedScopes()->toArray()
                : null,
            'interval' => $authorization->interval(),
            'lastPolledAt' => $authorization->lastPolledAt(),
            'denyError' => $authorization->denyError(),
        ]);

        $this->execute(
            fn (): mixed => $this->redis->eval(
                self::SAVE_SCRIPT,
                [$key, $userKey],
                [$ttl, $payload, $authorization->userCode, $authorization->deviceCodeHash, $this->deviceUserPrefix, $status],
            ),
            'Failed to save OAuth2 device authorization in Redis',
        );
    }

    public function findByDeviceCodeHash(string $deviceCodeHash): ?DeviceAuthorization
    {
        if ($deviceCodeHash === '') {
            return null;
        }

        return $this->execute(function () use ($deviceCodeHash): ?DeviceAuthorization {
            $key = $this->devicePrefix . $deviceCodeHash;
            $raw = $this->redis->get($key);

            if (!is_string($raw)) {
                return null;
            }

            $authorization = $this->decode($raw);

            if ($authorization === null) {
                $this->redis->del($key);

                return null;
            }

            return $authorization;
        }, 'Failed to find OAuth2 device authorization in Redis');
    }

    public function findByUserCode(string $userCode): ?DeviceAuthorization
    {
        if ($userCode === '') {
            return null;
        }

        return $this->execute(function () use ($userCode): ?DeviceAuthorization {
            $hash = $this->redis->get($this->deviceUserPrefix . $userCode);

            if (!is_string($hash) || $hash === '') {
                return null;
            }

            return $this->findByDeviceCodeHash($hash);
        }, 'Failed to find OAuth2 device authorization by user code in Redis');
    }

    public function consumeByDeviceCodeHash(string $deviceCodeHash): ?DeviceAuthorization
    {
        if ($deviceCodeHash === '') {
            return null;
        }

        return $this->execute(function () use ($deviceCodeHash): ?DeviceAuthorization {
            $key = $this->devicePrefix . $deviceCodeHash;
            $raw = $this->redis->eval(
                self::CONSUME_SCRIPT,
                [$key],
                [$this->deviceUserPrefix],
            );

            if (!is_string($raw)) {
                return null;
            }

            return $this->decode($raw);
        }, 'Failed to consume OAuth2 device authorization in Redis');
    }

    public function deleteByDeviceCodeHash(string $deviceCodeHash): void
    {
        if ($deviceCodeHash === '') {
            return;
        }

        $key = $this->devicePrefix . $deviceCodeHash;
        $this->execute(function () use ($key): void {
            $raw = $this->redis->get($key);
            $keys = [$key];

            if (is_string($raw)) {
                $decoded = Payload::decode($raw);
                $userCode = $decoded['userCode'] ?? null;
                if (is_string($userCode) && $userCode !== '') {
                    $keys[] = $this->deviceUserPrefix . $userCode;
                }
            }

            $this->redis->del(...$keys);
        }, 'Failed to delete OAuth2 device authorization from Redis');
    }

    public function deleteByUserCode(string $userCode): void
    {
        if ($userCode === '') {
            return;
        }

        $this->execute(function () use ($userCode): void {
            $hash = $this->redis->get($this->deviceUserPrefix . $userCode);

            if (is_string($hash) && $hash !== '') {
                $this->deleteByDeviceCodeHash($hash);

                return;
            }

            $this->redis->del($this->deviceUserPrefix . $userCode);
        }, 'Failed to delete OAuth2 device authorization by user code from Redis');
    }

    public function purge(): void
    {
        $this->execute(function (): void {
            $now = $this->now();

            foreach ($this->scanKeys('device:') as $key) {
                $raw = $this->redis->get($key);
                $decoded = is_string($raw) ? Payload::decode($raw) : null;
                $authorization = $decoded !== null ? $this->decode($raw) : null;

                if ($authorization !== null && !$authorization->isExpired($now)) {
                    continue;
                }

                $hash = substr($key, strlen($this->devicePrefix));
                $this->deleteByDeviceCodeHash($hash);
            }

            foreach ($this->scanKeys('device_user:') as $key) {
                $hash = $this->redis->get($key);

                if (!is_string($hash) || $hash === '' || $this->redis->exists($this->devicePrefix . $hash) === 0) {
                    $this->redis->del($key);
                }
            }
        }, 'Failed to purge OAuth2 device authorizations in Redis');
    }

    public function count(): int
    {
        $this->purge();

        return $this->execute(
            fn (): int => $this->scanCount('device:'),
            'Failed to count OAuth2 device authorizations in Redis',
        );
    }

    private function decode(string $raw): ?DeviceAuthorization
    {
        $data = Payload::decode($raw);

        if ($data === null) {
            return null;
        }

        try {
            $scopes = ScopeSet::fromArray(Payload::stringList($data, 'scopes'));
            $approvedRaw = $data['approvedScopes'] ?? null;
            $approvedScopes = null;

            if (is_array($approvedRaw) && array_is_list($approvedRaw)) {
                $approvedList = [];

                foreach ($approvedRaw as $scope) {
                    if (!is_string($scope)) {
                        throw new StoreException('Approved scopes must be strings');
                    }

                    $approvedList[] = $scope;
                }

                $approvedScopes = ScopeSet::fromArray($approvedList);
            }

            return new DeviceAuthorization(
                deviceCodeHash: Payload::string($data, 'deviceCodeHash'),
                userCode: Payload::string($data, 'userCode'),
                clientId: Payload::string($data, 'clientId'),
                scopes: $scopes,
                expiresAt: Payload::int($data, 'expiresAt'),
                createdAt: Payload::int($data, 'createdAt'),
                status: Payload::string($data, 'status'),
                userId: Payload::nullableString($data, 'userId'),
                approvedScopes: $approvedScopes,
                interval: Payload::int($data, 'interval'),
                lastPolledAt: Payload::nullableInt($data, 'lastPolledAt'),
                denyError: Payload::string($data, 'denyError'),
            );
        } catch (StoreException|InvalidArgumentException) {
            return null;
        }
    }
}
