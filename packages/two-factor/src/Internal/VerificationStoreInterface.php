<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Internal;

interface VerificationStoreInterface
{
    public function getEnabledSecret(string $userId): ?string;
}
