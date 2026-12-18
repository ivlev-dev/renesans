<?php

declare(strict_types=1);

namespace Renesans\Dns;

final class SoaRecord
{
    public readonly DnsName $mname;

    public readonly DnsName $rname;

    public function __construct(
        DnsName|string $mname,
        DnsName|string $rname,
        public readonly int $serial,
        public readonly int $refresh,
        public readonly int $retry,
        public readonly int $expire,
        public readonly int $minimum,
    ) {
        foreach ([
            'serial' => $serial,
            'refresh' => $refresh,
            'retry' => $retry,
            'expire' => $expire,
            'minimum' => $minimum,
        ] as $field => $value) {
            if ($value < 0 || $value > 4294967295) {
                throw new \InvalidArgumentException(\sprintf('SOA %s must be between 0 and 4294967295', $field));
            }
        }

        $this->mname = $mname instanceof DnsName ? $mname : new DnsName($mname);
        $this->rname = $rname instanceof DnsName ? $rname : new DnsName($rname);
    }
}
