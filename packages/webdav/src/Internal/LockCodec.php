<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use JsonException;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockScope;
use RuntimeException;

final class LockCodec
{
    public static function encode(Lock $lock): string
    {
        return \json_encode([
            'token' => $lock->token,
            'path' => $lock->path,
            'scope' => $lock->scope->value,
            'depth' => $lock->depth,
            'ownerXml' => $lock->ownerXml,
            'timeout' => $lock->timeout,
            'expiresAt' => $lock->expiresAt,
            'createdAt' => $lock->createdAt,
        ], \JSON_THROW_ON_ERROR);
    }

    public static function decode(string $payload): Lock
    {
        try {
            $data = \json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Lock store contains invalid JSON', 0, $exception);
        }

        if (!\is_array($data)) {
            throw new RuntimeException('Lock store entry must be an object');
        }

        $token = $data['token'] ?? null;
        $path = $data['path'] ?? null;
        $scope = $data['scope'] ?? null;
        $depth = $data['depth'] ?? null;
        $ownerXml = $data['ownerXml'] ?? null;
        $timeout = $data['timeout'] ?? null;
        $expiresAt = $data['expiresAt'] ?? null;
        $createdAt = $data['createdAt'] ?? null;

        if (
            !\is_string($token)
            || !\is_string($path)
            || !\is_string($scope)
            || !\is_int($depth)
            || !\is_string($ownerXml)
            || !\is_int($timeout)
            || ($expiresAt !== null && !\is_int($expiresAt))
            || ($createdAt !== null && !\is_int($createdAt))
        ) {
            throw new RuntimeException('Lock store entry has invalid structure');
        }

        $lockScope = LockScope::tryFrom($scope);

        if ($lockScope === null) {
            throw new RuntimeException('Lock store entry has invalid scope');
        }

        return new Lock(
            $token,
            $path,
            $lockScope,
            $depth,
            $ownerXml,
            $timeout,
            $expiresAt,
            $createdAt,
        );
    }
}
