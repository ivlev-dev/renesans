<?php

declare(strict_types=1);

namespace Renesans\Bindings\Orm\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\SchemaTool;
use Throwable;

final class SchemaDropCommand extends AbstractCommand
{
    public function __construct(private readonly Application $app)
    {
    }

    public function name(): string
    {
        return 'orm:schema:drop';
    }

    public function description(): string
    {
        return 'Drop the database schema for ORM entities';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(
            new InputOption('sql', null, InputOption::VALUE_NONE, 'Print SQL instead of executing'),
        );
        $definition->addOption(
            new InputOption('force', null, InputOption::VALUE_NONE, 'Drop schema without confirmation'),
        );
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $classes = $this->resolveClasses();

            if ($classes === []) {
                $output->writelnError('No entity classes configured (orm.classes).');

                return 1;
            }

            $entityManager = $this->app->get(EntityManager::class);

            if (!$entityManager instanceof EntityManager) {
                throw new OrmException('EntityManager service is invalid');
            }

            $schemaTool = new SchemaTool($entityManager, $classes);

            if ($input->getOption('sql') === true) {
                foreach ($schemaTool->getDropSql() as $sql) {
                    $output->writeln($sql);
                }

                return 0;
            }

            if ($input->getOption('force') !== true) {
                $output->writelnError('Use --force to drop the schema.');

                return 1;
            }

            $schemaTool->dropSchema();
            $output->writeln('Schema dropped.');

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }

    /**
     * @return list<string>
     */
    private function resolveClasses(): array
    {
        $classes = $this->app->config('orm.classes', []);

        if (!is_array($classes)) {
            throw new OrmException("Configuration 'orm.classes' must be an array of entity class names");
        }

        $resolved = [];

        foreach ($classes as $class) {
            if (!is_string($class) || trim($class) === '') {
                throw new OrmException("Configuration 'orm.classes' must contain non-empty entity class names");
            }

            $resolved[] = $class;
        }

        return $resolved;
    }
}
