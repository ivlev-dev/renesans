<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console;

use Renesans\Console\CommandInterface;
use Renesans\Console\Console;
use Renesans\Console\Interaction;
use Renesans\Console\Output;
use Renesans\Application\Application;
use Renesans\Console\Exception\ConsoleException;

final class ConsoleKernel
{
    private readonly Application $app;

    private ?Console $console = null;

    public function __construct(Application $app, ?Console $console = null)
    {
        $this->app = $app;

        if ($console !== null) {
            $this->console = $console;
        }
    }

    public function getConsole(): Console
    {
        if ($this->console !== null) {
            return $this->console;
        }

        $configured = $this->app->config('console.commands', []);

        if (!is_array($configured)) {
            throw new ConsoleException("Configuration 'console.commands' must be an array");
        }

        $console = new Console();

        foreach ($configured as $entry) {
            if ($entry instanceof CommandInterface) {
                $console->add($entry);
                continue;
            }

            if (!is_string($entry) || $entry === '') {
                throw new ConsoleException(
                    'Configured commands must be CommandInterface instances, class names or service ids',
                );
            }

            if (!$this->app->has($entry) && !class_exists($entry)) {
                throw new ConsoleException(
                    sprintf("Cannot resolve command '%s' from configuration 'console.commands'", $entry),
                );
            }

            $resolved = $this->app->get($entry);

            if (!$resolved instanceof CommandInterface) {
                throw new ConsoleException(
                    sprintf("Command '%s' must implement %s", $entry, CommandInterface::class),
                );
            }

            $console->add($resolved);
        }

        $this->console = $console;

        return $this->console;
    }

    /**
     * @param list<string>|null $argv
     */
    public function run(?array $argv = null, ?Output $output = null, ?Interaction $interaction = null): int
    {
        if (!$this->app->isBooted()) {
            $this->app->boot();
        }

        try {
            return $this->getConsole()->run($argv, $output, $interaction);
        } finally {
            $this->app->shutdown();
        }
    }
}
