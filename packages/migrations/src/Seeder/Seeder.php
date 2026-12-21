<?php

declare(strict_types=1);

namespace Renesans\Migrations\Seeder;

use Closure;
use Renesans\Migrations\Exception\MigrationException;

abstract class Seeder implements SeederInterface
{
    private ?SeederRunner $runner = null;

    /** @var (Closure(string): void)|null */
    private ?Closure $logger = null;

    /**
     * Seeders that must run before this seeder.
     *
     * @return list<class-string<SeederInterface>>
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * @param (callable(string): void)|null $logger
     */
    final public function attachRunner(SeederRunner $runner, ?callable $logger = null): void
    {
        $this->runner = $runner;
        $this->logger = $logger === null ? null : Closure::fromCallable($logger);
    }

    /**
     * Runs another seeder (and its dependencies) through the attached runner.
     *
     * @param string|list<string> $seeders
     */
    final protected function call(string|array $seeders): void
    {
        if ($this->runner === null) {
            throw new MigrationException(
                sprintf("Seeder '%s' is not attached to a SeederRunner", static::class),
            );
        }

        $this->runner->call($seeders);
    }

    final protected function log(string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($message);
        }
    }
}
