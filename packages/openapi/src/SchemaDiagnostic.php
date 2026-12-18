<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

final readonly class SchemaDiagnostic
{
    public function __construct(
        public string $subject,
        public string $message,
    ) {
    }
}
