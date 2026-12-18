# renesans/console

Artisan-подобная консоль: команды, аргументы и опции, ANSI-вывод, таблицы, прогресс-бар, интерактивный ввод и `ConsoleKernel` для `Application`.

## Установка

```bash
composer require renesans/console
```

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Console\AbstractCommand;
use Renesans\Console\Console;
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
        return 'Поприветствовать пользователя';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('name', 'Кого поздравить', false, 'world'));
        $definition->addOption(new InputOption('uppercase', 'u', InputOption::VALUE_NONE, 'Верхний регистр'));
        $definition->addOption(new InputOption('times', 't', InputOption::VALUE_REQUIRED, 'Сколько раз', 1));
        $definition->addOption(new InputOption(
            'tag',
            'T',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Теги',
        ));
    }

    public function execute(Input $input, Output $output): int
    {
        $text = 'Hello, ' . $input->getArgument('name') . '!';

        if ($input->getOption('uppercase') === true) {
            $text = strtoupper($text);
        }

        $tags = $input->getOption('tag');

        if (is_array($tags) && $tags !== []) {
            $text .= ' [' . implode(',', $tags) . ']';
        }

        for ($i = 0; $i < (int) $input->getOption('times'); $i++) {
            $output->writeln($text);
        }

        return 0;
    }
}

$console = new Console();
$console->add(new GreetCommand());
exit($console->run(['bin/console', 'greet', 'Alice', '-u', '--times=2', '--tag=a', '-T', 'b']));
```

## Команды

- [`CommandInterface`](src/CommandInterface.php): `name(): string`, `description(): string`, `configure(InputDefinition $definition): void`, `execute(Input $input, Output $output): int`.
- [`AbstractCommand`](src/AbstractCommand.php) реализует `CommandInterface` и `InteractiveCommandInterface`; достаточно переопределить `execute()` и при необходимости `name()`, `description()`, `configure()`, `interact()`.
- [`InteractiveCommandInterface`](src/InteractiveCommandInterface.php): `interact(Input $input, Output $output, Interaction $interaction): void` — вызывается до `execute()`, если не передан глобальный флаг `--no-interaction`.
- [`Console`](src/Console.php): `add(CommandInterface)`, `get(string $name)`, `has(string $name)`, `commands()` (отсортированы по имени), `buildDefinition(CommandInterface)`, `run(?array $argv = null, ?Output $output = null, ?Interaction $interaction = null): int`. Встроенные команды `list` и `help`.
- Коды возврата `Console::run()`: код команды; `2` — неизвестная команда или невалидный ввод; `1` — любое другое исключение команды (сообщение выводится в stderr).

Глобальные опции, добавляемые к каждой команде: `--help`/`-h`, `--quiet`/`-q`, `--verbose`/`-v` (устанавливает `VERBOSITY_VERBOSE`), `--no-interaction`/`-n`, `--ansi`, `--no-ansi`. Без аргументов или с `--help`/`-h` запускается `list`.

## Аргументы и опции

- [`InputArgument`](src/InputArgument.php): `new InputArgument(string $name, string $description = '', bool $required = false, mixed $default = null, bool $isArray = false)`. Имя — `^[a-z][a-z0-9_-]*$`; обязательный аргумент не может иметь default; обязательный аргумент нельзя добавить после необязательного. Массивный аргумент забирает все оставшиеся позиционные токены.
- [`InputOption`](src/InputOption.php): `new InputOption(string $name, ?string $shortcut = null, int $mode = VALUE_NONE, string $description = '', mixed $default = null)`. Режимы: `VALUE_NONE`, `VALUE_REQUIRED`, `VALUE_OPTIONAL`, `VALUE_IS_ARRAY` (последний комбинируется с REQUIRED/OPTIONAL). `VALUE_NONE` и `VALUE_IS_ARRAY` нельзя сочетать с конфликтующими режимами; shortcut — один символ `[A-Za-z0-9]`.
- [`InputDefinition`](src/InputDefinition.php): `addArgument()`, `addOption()`, `getArguments()`, `getOptions()`, `hasArgument()`, `getArgument()`, `hasOption()`, `getOption()`, `parse(array $tokens): Input`.
- [`Input`](src/Input.php): `getArgument()`, `getArguments()`, `getOption()`, `getOptions()`, `hasArgument()`. `hasOption($name)` возвращает `true`, только если опция была **явно передана** в командной строке (а не взята по умолчанию).

Поддерживается синтаксис `--opt=value`, `--opt value`, `-o`, `-ovalue`, `-o=value`, группировка коротких флагов (`-uv`), `--` для прекращения разбора опций, повторение массивных опций. Ошибки разбора — `InvalidInputException`.

## Вывод и утилиты

- [`Output`](src/Output.php): конструктор `new Output(mixed $stdout = null, mixed $stderr = null, ?bool $decorated = null)`; потоки по умолчанию — `STDOUT`/`STDERR`. Методы `write()`, `writeln()`, `writeError()`, `writelnError()`, `setDecorated()`, `isDecorated()`, `setQuiet()`, `isQuiet()`, `setVerbosity()`, `getVerbosity()`, `formatTags()`, `stripTags()`. Константы `VERBOSITY_QUIET` (0) … `VERBOSITY_DEBUG` (4). Автоопределение ANSI отключается при `NO_COLOR`, `TERM=dumb` или не-TTY потоке.
- Теги: `<info>`, `<comment>`, `<question>`, `<error>`, `<fg=red>` (black/red/green/yellow/blue/magenta/cyan/white), `<bg=...>`, `<options=bold|underscore>`. Экранирование литерального `<` — `\<`. В quiet-режиме stdout подавляется, stderr продолжает писать без цветов.
- [`Table`](src/Table.php): `new Table(array $headers = [], array $rows = [])`, `setHeaders()`, `addRow()`, `setRows()`, `render(Output $output): void`.
- [`ProgressBar`](src/ProgressBar.php): `new ProgressBar(Output $output, int $max = 0)`, `start(?int $max = null)`, `advance(int $step = 1)`, `setProgress(int $progress)`, `finish()`, `getProgress()`, `getMax()`. Анимация только для decorated-вывода; для не-TTY выводится одна итоговая строка.
- [`Interaction`](src/Interaction.php): `new Interaction(mixed $input = null, ?Output $output = null)`, `ask(string $question, ?string $default = null, ?callable $validator = null): mixed`, `confirm(string $question, bool $default = true): bool` (понимает `y/yes/д/да` и `n/no/н/нет`), `choice(string $question, array $choices, mixed $default = null): mixed` (список возвращает выбранную строку, ассоциативный массив — ключ). До 100 попыток при невалидном вводе, затем `ConsoleException`.

## ConsoleKernel и bin/console

[`ConsoleKernel`](src/ConsoleKernel.php): конструктор `new ConsoleKernel(Application $app, ?Console $console = null)`. `getConsole()` лениво создаёт `Console` и добавляет команды из `console.commands` — массив экземпляров `CommandInterface`, имён классов или id сервисов контейнера. `run(?array $argv = null, ?Output $output = null, ?Interaction $interaction = null): int` при необходимости вызывает `Application::boot()`, запускает консоль и в `finally` вызывает `Application::shutdown()`.

Корневой [`bin/console`](../../bin/console) создаёт `Application` для корня репозитория и запускает `ConsoleKernel`. В каталоге проекта команды описываются секцией:

```php
<?php

declare(strict_types=1);

return [
    'commands' => [
        GreetCommand::class,
    ],
];
```

## Интеграция

Зависит от `renesans/application`, `renesans/config`, `renesans/di`. Ошибки пакета наследуют [`ConsoleException`](src/Exception/ConsoleException.php): `InvalidInputException`, `CommandNotFoundException`.

## Тесты

```bash
make test ARGS="--testsuite=Console"
docker compose exec -T php ./vendor/bin/phpunit packages/console/tests
```
