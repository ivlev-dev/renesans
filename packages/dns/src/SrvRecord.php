<?php

declare(strict_types=1);

namespace Renesans\Dns;

final class SrvRecord
{
    public readonly DnsName $target;

    public function __construct(
        public readonly int $priority,
        public readonly int $weight,
        public readonly int $port,
        DnsName|string $target,
    ) {
        foreach (['priority' => $priority, 'weight' => $weight, 'port' => $port] as $field => $value) {
            if ($value < 0 || $value > 65535) {
                throw new \InvalidArgumentException(\sprintf('SRV %s must be between 0 and 65535', $field));
            }
        }

        $this->target = $target instanceof DnsName ? $target : new DnsName($target);
    }
}
