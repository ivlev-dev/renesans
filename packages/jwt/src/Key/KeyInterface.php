<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use Renesans\Jwt\Algorithm;

interface KeyInterface
{
    public function kid(): ?string;

    public function algorithm(): ?Algorithm;

    public function keyType(): string;

    public function supportsAlgorithm(Algorithm $algorithm): bool;
}
