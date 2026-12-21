<?php

declare(strict_types=1);

namespace Renesans\Http\Serialization;

interface PayloadNormalizerInterface
{
    public function normalize(mixed $value, bool $xml = false): mixed;
}
