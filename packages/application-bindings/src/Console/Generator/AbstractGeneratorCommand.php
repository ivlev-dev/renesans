<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console\Generator;

use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Throwable;

abstract class AbstractGeneratorCommand extends AbstractCommand
{
    private const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    public function __construct(
        protected readonly Application $app,
    ) {
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument(
            'name',
            'Class name, optionally with a sub-namespace (for example UserController or Admin/UserController)',
            true,
        ));
        $definition->addOption(new InputOption(
            'path',
            null,
            InputOption::VALUE_REQUIRED,
            'Base directory for the generated file (relative to the application base path or absolute)',
        ));
        $definition->addOption(new InputOption(
            'namespace',
            null,
            InputOption::VALUE_REQUIRED,
            'Base namespace for the generated class',
        ));
        $definition->addOption(new InputOption(
            'force',
            null,
            InputOption::VALUE_NONE,
            'Overwrite an existing file',
        ));
        $definition->addOption(new InputOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Show the target path without writing the file',
        ));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $rawName = $input->getArgument('name');

            if (!is_string($rawName) || trim($rawName) === '') {
                $output->writelnError('Class name cannot be empty.');

                return 1;
            }

            $baseNamespace = $this->resolveBaseNamespace($input);
            $this->validateNamespace($baseNamespace);

            $baseDirectory = $this->resolveBaseDirectory($input);
            [$namespace, $shortClass, $relativeSegments] = $this->parseName($rawName, $baseNamespace);

            $directory = $baseDirectory;

            if ($relativeSegments !== []) {
                $directory .= DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $relativeSegments);
            }

            $file = $directory . DIRECTORY_SEPARATOR . $shortClass . '.php';
            $force = $input->getOption('force') === true;
            $exists = is_file($file);

            if ($input->getOption('dry-run') === true) {
                $output->writeln(sprintf('%s: %s', $exists ? 'Would overwrite' : 'Would create', $file));

                return 0;
            }

            if ($exists && !$force) {
                $output->writelnError(sprintf('File already exists: %s (use --force to overwrite).', $file));

                return 1;
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
                $output->writelnError(sprintf('Unable to create directory: %s', $directory));

                return 1;
            }

            $code = $this->render($namespace, $shortClass);

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (@file_put_contents($file, $code) === false) {
                $output->writelnError(sprintf('Unable to write file: %s', $file));

                return 1;
            }

            $output->writeln($file);

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }

    abstract protected function type(): string;

    abstract protected function defaultPath(): string;

    abstract protected function defaultNamespace(): string;

    abstract protected function render(string $namespace, string $shortClass): string;

    protected function configPathKey(): string
    {
        return 'console.generators.' . $this->type() . '.path';
    }

    protected function configNamespaceKey(): string
    {
        return 'console.generators.' . $this->type() . '.namespace';
    }

    private function resolveBaseDirectory(Input $input): string
    {
        $pathOption = $input->getOption('path');
        $configured = $pathOption !== null
            ? $pathOption
            : $this->app->config($this->configPathKey(), $this->defaultPath());

        if (!is_string($configured) || trim($configured) === '') {
            throw new InvalidArgumentException(sprintf(
                'The generator path (%s) must be a non-empty string.',
                $this->configPathKey(),
            ));
        }

        $path = trim($configured);

        if (!str_starts_with($path, '/')) {
            $path = $this->app->basePath($path);
        }

        return rtrim($path, '/\\');
    }

    private function resolveBaseNamespace(Input $input): string
    {
        $namespaceOption = $input->getOption('namespace');
        $configured = $namespaceOption !== null
            ? $namespaceOption
            : $this->app->config($this->configNamespaceKey(), $this->defaultNamespace());

        if (!is_string($configured) || trim($configured) === '') {
            throw new InvalidArgumentException(sprintf(
                'The generator namespace (%s) must be a non-empty string.',
                $this->configNamespaceKey(),
            ));
        }

        return trim(trim($configured), '\\');
    }

    /**
     * @return array{0: string, 1: string, 2: list<string>}
     */
    private function parseName(string $rawName, string $baseNamespace): array
    {
        $normalized = trim(str_replace('/', '\\', trim($rawName)), '\\');

        if ($normalized === '') {
            throw new InvalidArgumentException('Class name cannot be empty.');
        }

        $prefix = $baseNamespace . '\\';

        if (str_starts_with($normalized, $prefix)) {
            $normalized = substr($normalized, strlen($prefix));
        }

        $segments = explode('\\', $normalized);

        foreach ($segments as $segment) {
            if (preg_match(self::IDENTIFIER_PATTERN, $segment) !== 1) {
                throw new InvalidArgumentException(sprintf("Invalid class name '%s'.", $rawName));
            }
        }

        $shortClass = array_pop($segments);
        $relativeSegments = $segments;
        $namespace = $relativeSegments === []
            ? $baseNamespace
            : $baseNamespace . '\\' . implode('\\', $relativeSegments);

        return [$namespace, $shortClass, $relativeSegments];
    }

    private function validateNamespace(string $namespace): void
    {
        if ($namespace === '') {
            throw new InvalidArgumentException('Namespace cannot be empty.');
        }

        foreach (explode('\\', $namespace) as $segment) {
            if (preg_match(self::IDENTIFIER_PATTERN, $segment) !== 1) {
                throw new InvalidArgumentException(sprintf("Invalid namespace '%s'.", $namespace));
            }
        }
    }
}
