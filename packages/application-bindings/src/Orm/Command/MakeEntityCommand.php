<?php

declare(strict_types=1);

namespace Renesans\Bindings\Orm\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\Orm\Internal\NamingStrategy;
use Throwable;

final class MakeEntityCommand extends AbstractCommand
{
    private const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    public function __construct(private readonly Application $app)
    {
    }

    public function name(): string
    {
        return 'make:entity';
    }

    public function description(): string
    {
        return 'Create a new entity class';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(
            new InputArgument('name', 'Entity class name (for example User or App\\Entity\\User)', true),
        );
        $definition->addOption(
            new InputOption('table', null, InputOption::VALUE_REQUIRED, 'Database table name (defaults to snake_case class name)'),
        );
        $definition->addOption(
            new InputOption('path', null, InputOption::VALUE_REQUIRED, 'Directory where the entity file will be created'),
        );
        $definition->addOption(
            new InputOption('force', null, InputOption::VALUE_NONE, 'Overwrite an existing file'),
        );
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $rawName = $input->getArgument('name');

            if (!is_string($rawName) || $rawName === '') {
                $output->writelnError('Invalid entity class name.');

                return 1;
            }

            $segments = explode('\\', $rawName);

            foreach ($segments as $segment) {
                if (preg_match(self::IDENTIFIER_PATTERN, $segment) !== 1) {
                    $output->writelnError("Invalid entity class name '$rawName'.");

                    return 1;
                }
            }

            $short = (string) array_pop($segments);
            $namespace = implode('\\', $segments);

            $table = NamingStrategy::toSnake($short);

            if ($input->hasOption('table')) {
                $configuredTable = $input->getOption('table');

                if (!is_string($configuredTable) || trim($configuredTable) === '') {
                    $output->writelnError('The --table option must be a non-empty table name.');

                    return 1;
                }

                $table = $configuredTable;
            }

            if (preg_match(self::IDENTIFIER_PATTERN, $table) !== 1) {
                $output->writelnError("Invalid table name '$table'.");

                return 1;
            }

            $directory = $this->app->basePath('src/Entity');

            if ($input->hasOption('path')) {
                $configuredPath = $input->getOption('path');

                if (!is_string($configuredPath) || trim($configuredPath) === '') {
                    $output->writelnError('The --path option must be a non-empty directory path.');

                    return 1;
                }

                $directory = $configuredPath;
            }

            $directory = rtrim($directory, '/\\');
            $file = $directory . DIRECTORY_SEPARATOR . $short . '.php';
            $force = $input->getOption('force') === true;

            if (file_exists($file) && !$force) {
                $output->writelnError("Entity file already exists: $file");

                return 1;
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
                $output->writelnError("Unable to create directory: $directory");

                return 1;
            }

            $namespaceBlock = $namespace !== '' ? "namespace {$namespace};\n\n" : '';
            $code = <<<PHP
<?php

declare(strict_types=1);

{$namespaceBlock}use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;

#[Entity(table: '{$table}')]
class {$short}
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int \$id = null;

    public function getId(): ?int
    {
        return \$this->id;
    }

    public function setId(?int \$id): void
    {
        \$this->id = \$id;
    }
}

PHP;

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (@file_put_contents($file, $code) === false) {
                $output->writelnError("Unable to write entity file: $file");

                return 1;
            }

            $output->writeln($file);

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }
}
