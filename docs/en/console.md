# Console and CLI

The console package (`renesans/console`) provides Artisan-like commands, arguments/options, ANSI
output, tables, progress bars and interactive input. `ConsoleKernel` and application commands moved
to `renesans/application-bindings` (`Renesans\Bindings\Console\ConsoleKernel`; namespace
`Renesans\Bindings\Console\Command` and domain commands such as `Renesans\Bindings\Migrations\Command`).
The skeleton entry point is `skeleton/bin/console`.

## Define a command

```php
<?php

declare(strict_types=1);

use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;

final class GreetCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'greet';
    }

    public function description(): string
    {
        return 'Greet a user';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('name', 'Name', false, 'world'));
        $definition->addOption(new InputOption('uppercase', 'u', InputOption::VALUE_NONE, 'Upper case'));
    }

    public function execute(Input $input, Output $output): int
    {
        $name = (string) $input->getArgument('name');
        $text = 'Hello, ' . $name . '!';
        if ($input->getOption('uppercase') === true) {
            $text = strtoupper($text);
        }
        $output->writeln($text);

        return 0;
    }
}
```

Commands extend `AbstractCommand` (or implement `CommandInterface`/`InteractiveCommandInterface`),
declare arguments/options in `configure()` and return an exit code from `execute()`. Output supports
ANSI formatting, tables, progress bars and interactive prompts (`Output`, `Input`).

## ConsoleKernel

```php
use Renesans\Application\Application;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Config\Config;

$app = new Application(__DIR__, new Config([
    'console' => ['commands' => [GreetCommand::class]],
]));

exit((new ConsoleKernel($app))->run());
```

Commands are resolved from the DI container (autowiring); providers and commands live in
`renesans/application-bindings` (`Renesans\Bindings\<Domain>`) and append their commands to
`console.commands`. `ext-pcntl` is optional for the console; `queue:work`/`schedule:work` intercept
`SIGTERM`/`SIGINT` only when it is available. Built-in commands:
`list`, `help`. Global options: `--help`, `--quiet`, `--verbose`, `--no-interaction`, `--ansi`,
`--no-ansi`. Exit codes: `0` success, `2` unknown command or invalid input, `1` exception from a
command.

## Skeleton commands

```bash
docker compose exec -T php php skeleton/bin/console list
docker compose exec -T php php skeleton/bin/console help migrate
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console migrate:status
docker compose exec -T php php skeleton/bin/console migrate:rollback
docker compose exec -T php php skeleton/bin/console migrate:diff
docker compose exec -T php php skeleton/bin/console make:migration
docker compose exec -T php php skeleton/bin/console orm:schema:create
docker compose exec -T php php skeleton/bin/console orm:schema:drop
docker compose exec -T php php skeleton/bin/console make:entity
docker compose exec -T php php skeleton/bin/console app:hello Renesans
docker compose exec -T php php skeleton/bin/console serve --no-watch --address=127.0.0.1:8090
```

Background/queue commands (providers registered in `app.providers`):

```bash
php bin/console queue:work --connection=redis --queue=default
php bin/console queue:failed --connection=database --limit=20
php bin/console queue:retry all
php bin/console queue:flush
php bin/console schedule:list
php bin/console schedule:run
php bin/console schedule:work
```

`serve` is the dev-mode supervisor (inotify watch + auto restart); in production run the entry point
directly or under `renesans/runtime`, not `serve`. `queue:work`/`schedule:work` handle
`SIGTERM`/`SIGINT` gracefully and are intended to run under systemd/supervisor.

## Limitations

- Console is CLI-only; there is no REPL or built-in Make-like task runner.
- Interactive prompts require a TTY (`--no-interaction` disables them in scripts/CI).
- Output formatting is ANSI-based; Windows terminals without ANSI support are not a target.
- Command output is not automatically logged; use `Logger` in the command/service for persistent
  logs.
- Built-in `list`/`help` cover registered commands only; lazy package providers must be registered
  in `app.providers` to expose their commands.
- `serve` uses inotify and is for development only (not production).

See also: [Russian config/DI/console guide](../guides/config-di-console.md),
[Queue and scheduler](../guides/queue-scheduler.md), [Dev mode](../guides/dev-mode.md).
