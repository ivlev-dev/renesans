<?php

declare(strict_types=1);

namespace Renesans\WebDav;

interface AtomicDavBackendInterface extends DavBackendInterface
{
    public function replace(string $source, string $destination): void;
}
