<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Renesans\OAuth2\Server\Model\PushedAuthorizationRequest;

interface PushedAuthorizationRequestStoreInterface
{
    public function save(PushedAuthorizationRequest $request): void;

    public function find(string $requestUri): ?PushedAuthorizationRequest;

    public function consume(string $requestUri): ?PushedAuthorizationRequest;

    public function delete(string $requestUri): void;

    public function purge(): void;

    public function count(): int;
}
