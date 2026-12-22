<?php

declare(strict_types=1);

namespace Renesans\Server;

final readonly class UdpDatagram
{
    public function __construct(
        public string $data,
        public string $peer,
        public string $local,
    ) {
    }
}
