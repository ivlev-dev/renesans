<?php

declare(strict_types=1);

namespace App\Command;

use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\DevServer\ChildProcess;
use Renesans\DevServer\DevServer;
use Renesans\DevServer\DevServerOptions;

final class ServeCommand extends AbstractCommand
{
    private const DEFAULT_WATCH_PATHS = [
        'bootstrap.php',
        'public',
        'src',
        'config',
        'migrations',
    ];

    private const IGNORE_PATTERNS = [
        'vendor',
        'node_modules',
        '.git',
        'storage',
        'var',
        '.phpunit.cache',
    ];

    private const EXTENSIONS = [
        'php',
        'env',
        'json',
        'xml',
        'yaml',
        'yml',
    ];

    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'serve';
    }

    public function description(): string
    {
        return 'Start the HTTP server (dev mode with inotify watching and auto-restart by default)';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption(
            'no-watch',
            null,
            InputOption::VALUE_NONE,
            'Run the HTTP server without file watching',
        ));
        $definition->addOption(new InputOption(
            'prod',
            null,
            InputOption::VALUE_NONE,
            'Alias for --no-watch: run the HTTP server without file watching',
        ));
        $definition->addOption(new InputOption(
            'watch',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Additional file or directory to watch (repeatable, relative to cwd or skeleton)',
        ));
        $definition->addOption(new InputOption(
            'address',
            null,
            InputOption::VALUE_REQUIRED,
            'HTTP address passed to the server as HTTP_ADDRESS (for example 127.0.0.1:8080)',
        ));
    }

    public function execute(Input $input, Output $output): int
    {
        $basePath = $this->app->basePath();
        $entry = $basePath . '/public/index.php';

        if (!is_file($entry)) {
            $output->writelnError(sprintf('HTTP entry point not found: %s', $entry));

            return 1;
        }

        $env = [];
        $address = $input->getOption('address');

        if ($address !== null) {
            if (!is_string($address) || trim($address) === '') {
                $output->writelnError('Option --address must be a non-empty host:port string');

                return 1;
            }

            $env['HTTP_ADDRESS'] = trim($address);
        }

        $command = [PHP_BINARY, $entry];

        if ($this->isOptionEnabled($input, 'no-watch') || $this->isOptionEnabled($input, 'prod')) {
            return $this->runWithoutWatcher($command, $basePath, $env, $output);
        }

        $watchPaths = $this->resolveWatchPaths($basePath, $input, $output);

        if ($watchPaths === null) {
            return 1;
        }

        $options = new DevServerOptions(
            watchPaths: $watchPaths,
            ignorePatterns: self::IGNORE_PATTERNS,
            extensions: self::EXTENSIONS,
            workingDirectory: $basePath,
            env: $env,
            verbose: $output->getVerbosity() >= Output::VERBOSITY_VERBOSE,
        );

        $server = new DevServer(
            $command,
            $options,
            static function (string $message) use ($output): void {
                $output->writeln($message);
            },
        );

        return $server->run();
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    private function runWithoutWatcher(array $command, string $basePath, array $env, Output $output): int
    {
        $process = new ChildProcess($command, $basePath, $env);

        $stopSignal = null;
        $previousAsync = pcntl_async_signals();
        pcntl_async_signals(true);
        $handlers = [];

        foreach ([SIGINT, SIGTERM] as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function (int $received) use (&$stopSignal): void {
                $stopSignal = $received;
            });
        }

        $handlers[SIGHUP] = pcntl_signal_get_handler(SIGHUP);
        pcntl_signal(SIGHUP, static function () use ($process): void {
            $process->sendSignal(SIGHUP);
        });

        try {
            while ($stopSignal === null && $process->isRunning()) {
                usleep(50000);
            }

            if ($stopSignal !== null) {
                $process->stop(5.0);

                return 0;
            }

            return $process->wait();
        } finally {
            if ($process->isRunning()) {
                $process->stop(5.0);
            }

            $process->close();

            foreach ($handlers as $signal => $handler) {
                if (is_int($handler)) {
                    pcntl_signal($signal, $handler);
                } else {
                    pcntl_signal($signal, $handler);
                }
            }

            pcntl_async_signals($previousAsync);
        }
    }

    /**
     * @return list<string>|null
     */
    private function resolveWatchPaths(string $basePath, Input $input, Output $output): ?array
    {
        $paths = [];

        foreach (self::DEFAULT_WATCH_PATHS as $relative) {
            $candidate = $basePath . '/' . $relative;

            if (file_exists($candidate)) {
                $paths[] = realpath($candidate) ?: $candidate;
            }
        }

        $extra = $input->getOption('watch');

        if (is_array($extra)) {
            $cwd = getcwd();

            foreach ($extra as $item) {
                if (!is_string($item) || trim($item) === '') {
                    throw new InvalidArgumentException('Option --watch must be a non-empty path');
                }

                $resolved = $this->resolveWatchPath(trim($item), $basePath, $cwd === false ? '.' : $cwd);

                if ($resolved === null) {
                    $output->writelnError(sprintf('Watch path does not exist: %s', $item));

                    return null;
                }

                $paths[] = $resolved;
            }
        }

        if ($paths === []) {
            $output->writelnError('No watch paths found');

            return null;
        }

        return array_values(array_unique($paths));
    }

    private function resolveWatchPath(string $path, string $basePath, string $cwd): ?string
    {
        $candidates = str_starts_with($path, '/')
            ? [$path]
            : [$cwd . '/' . $path, $basePath . '/' . $path];

        foreach ($candidates as $candidate) {
            if (file_exists($candidate)) {
                return realpath($candidate) ?: $candidate;
            }
        }

        return null;
    }

    private function isOptionEnabled(Input $input, string $name): bool
    {
        return $input->getOption($name) === true;
    }
}
