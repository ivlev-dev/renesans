<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests\Support;

use OpenSSLAsymmetricKey;

final readonly class TestKey
{
    /**
     * @param array<int, int|string> $coseKey
     */
    public function __construct(
        public int $alg,
        public OpenSSLAsymmetricKey|string $privateKey,
        public array $coseKey,
        public string $publicKeyPem,
    ) {
    }
}
