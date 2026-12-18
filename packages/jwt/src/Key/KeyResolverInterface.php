<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

interface KeyResolverInterface
{
    public function resolve(?string $kid, string $alg): KeyInterface;
}
