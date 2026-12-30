<?php

declare(strict_types=1);

namespace App\Command;

use Renesans\Application\Application;
use Renesans\Config\ConfigCache;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Throwable;

final class ConfigClearCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'config:clear';
    }

    public function description(): string
    {
        return 'Remove the cached configuration file';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption(
            'path',
            null,
            InputOption::VALUE_REQUIRED,
            'Cache file path (relative to the application base path or absolute)',
        ));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $configured = $input->getOption('path');

            if ($configured === null) {
                $configured = $this->app->config('console.config_cache.path');
            }

            if ($configured === null) {
                $configured = ConfigCache::defaultPath($this->app->basePath());
            }

            if (!is_string($configured) || trim($configured) === '') {
                $output->writelnError('The configuration cache path must be a non-empty string.');

                return 1;
            }

            $path = trim($configured);

            if (!str_starts_with($path, '/')) {
                $path = $this->app->basePath($path);
            }

            if (ConfigCache::clear($path)) {
                $output->writeln(sprintf('Configuration cache cleared: %s.', $path));
            } else {
                $output->writeln(sprintf('No configuration cache found at %s.', $path));
            }

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }
}
