<?php

declare(strict_types=1);

namespace Renesans\Migrations\Command;

final class MigrateSeedCommand extends SeedCommand
{
    public function name(): string
    {
        return 'migrate:seed';
    }

    public function description(): string
    {
        return 'Run database seeders (alias of db:seed)';
    }
}
