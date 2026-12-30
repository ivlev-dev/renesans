<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

final class JavaScript
{
    /**
     * @param array<string, mixed>|null $scope
     */
    public function __construct(
        public readonly string $code,
        public readonly ?array $scope = null,
    ) {
    }
}
