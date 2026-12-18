<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final readonly class LockInfo
{
    public function __construct(
        public LockScope $scope,
        public string $ownerXml = '',
    ) {
    }
}
