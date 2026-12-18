<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Renesans\OAuth2\Server\Model\DeviceAuthorization;

interface DeviceCodeStoreInterface
{
    public function save(DeviceAuthorization $authorization): void;

    public function findByDeviceCodeHash(string $deviceCodeHash): ?DeviceAuthorization;

    public function findByUserCode(string $userCode): ?DeviceAuthorization;

    public function consumeByDeviceCodeHash(string $deviceCodeHash): ?DeviceAuthorization;

    public function deleteByDeviceCodeHash(string $deviceCodeHash): void;

    public function deleteByUserCode(string $userCode): void;

    public function purge(): void;

    public function count(): int;
}
