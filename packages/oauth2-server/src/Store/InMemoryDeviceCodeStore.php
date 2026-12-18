<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Closure;
use InvalidArgumentException;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;

final class InMemoryDeviceCodeStore implements DeviceCodeStoreInterface
{
    /**
     * @var array<string, DeviceAuthorization>
     */
    private array $codes = [];

    /**
     * @var array<string, string>
     */
    private array $userCodeIndex = [];

    private ?int $minExpiresAt = null;

    public function __construct(
        private readonly ?Closure $clock = null,
    ) {
    }

    public function save(DeviceAuthorization $authorization): void
    {
        if ($authorization->deviceCodeHash === '') {
            throw new InvalidArgumentException('Device code hash must not be empty');
        }

        if ($authorization->userCode === '') {
            throw new InvalidArgumentException('User code must not be empty');
        }

        $this->purge();
        $this->codes[$authorization->deviceCodeHash] = $authorization;
        $this->userCodeIndex[$authorization->userCode] = $authorization->deviceCodeHash;

        if ($this->minExpiresAt === null || $authorization->expiresAt < $this->minExpiresAt) {
            $this->minExpiresAt = $authorization->expiresAt;
        }
    }

    public function findByDeviceCodeHash(string $deviceCodeHash): ?DeviceAuthorization
    {
        if ($deviceCodeHash === '') {
            return null;
        }

        return $this->codes[$deviceCodeHash] ?? null;
    }

    public function findByUserCode(string $userCode): ?DeviceAuthorization
    {
        if ($userCode === '') {
            return null;
        }

        $hash = $this->userCodeIndex[$userCode] ?? null;

        if ($hash === null) {
            return null;
        }

        return $this->findByDeviceCodeHash($hash);
    }

    public function consumeByDeviceCodeHash(string $deviceCodeHash): ?DeviceAuthorization
    {
        $authorization = $this->findByDeviceCodeHash($deviceCodeHash);

        if ($authorization === null) {
            return null;
        }

        $this->remove($authorization);

        return $authorization;
    }

    public function deleteByDeviceCodeHash(string $deviceCodeHash): void
    {
        $authorization = $this->codes[$deviceCodeHash] ?? null;

        if ($authorization !== null) {
            $this->remove($authorization);
        }
    }

    public function deleteByUserCode(string $userCode): void
    {
        $hash = $this->userCodeIndex[$userCode] ?? null;

        if ($hash !== null) {
            $this->deleteByDeviceCodeHash($hash);
        }
    }

    public function purge(): void
    {
        if ($this->codes === []) {
            return;
        }

        $now = $this->now();

        if ($this->minExpiresAt !== null && $now < $this->minExpiresAt) {
            return;
        }

        $minExpiresAt = null;

        foreach ($this->codes as $authorization) {
            if ($authorization->isExpired($now)) {
                $this->remove($authorization);

                continue;
            }

            if ($minExpiresAt === null || $authorization->expiresAt < $minExpiresAt) {
                $minExpiresAt = $authorization->expiresAt;
            }
        }

        $this->minExpiresAt = $minExpiresAt;
    }

    public function count(): int
    {
        $this->purge();

        return count($this->codes);
    }

    private function remove(DeviceAuthorization $authorization): void
    {
        unset($this->codes[$authorization->deviceCodeHash]);

        if (($this->userCodeIndex[$authorization->userCode] ?? null) === $authorization->deviceCodeHash) {
            unset($this->userCodeIndex[$authorization->userCode]);
        }

        if ($this->minExpiresAt !== null && $authorization->expiresAt <= $this->minExpiresAt) {
            $this->minExpiresAt = null;
        }
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
