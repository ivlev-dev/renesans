<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Renesans\OAuth2\Server\Model\AuthorizationCode;

interface AuthorizationCodeStoreInterface
{
    public function save(AuthorizationCode $code): void;

    public function find(string $codeHash): ?AuthorizationCode;

    public function consume(string $codeHash): ?AuthorizationCode;

    public function delete(string $codeHash): void;

    public function purge(): void;

    public function count(): int;
}
