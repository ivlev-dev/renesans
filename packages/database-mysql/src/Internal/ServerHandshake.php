<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

final class ServerHandshake
{
    public function __construct(
        public readonly int $protocolVersion,
        public readonly string $serverVersion,
        public readonly int $connectionId,
        public readonly string $authPluginData,
        public readonly int $capabilities,
        public readonly int $charset,
        public readonly int $statusFlags,
        public readonly string $authPluginName,
    ) {
    }

    public function supports(int $capability): bool
    {
        return ($this->capabilities & $capability) === $capability;
    }
}
