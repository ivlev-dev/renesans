<?php

declare(strict_types=1);

namespace Renesans\Dns;

final class MxRecord
{
    public readonly DnsName $exchange;

    public function __construct(
        public readonly int $preference,
        DnsName|string $exchange,
    ) {
        if ($preference < 0 || $preference > 65535) {
            throw new \InvalidArgumentException('MX preference must be between 0 and 65535');
        }

        $this->exchange = $exchange instanceof DnsName ? $exchange : new DnsName($exchange);
    }
}
