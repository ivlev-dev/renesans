# renesans/console

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Artisan-подобная консоль: команды, аргументы и опции, ANSI-вывод, таблицы, прогресс-бар, интерактивный ввод и `ConsoleKernel` для `Application`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/console":"0.1.0"}}}'
composer require renesans/console:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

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

[`ConsoleKernel`](../application-bindings/src/Console/ConsoleKernel.php): конструктор `new ConsoleKernel(Application $app, ?Console $console = null)`. `getConsole()` лениво создаёт `Console` и добавляет команды из `console.commands` — массив экземпляров `CommandInterface`, имён классов или id сервисов контейнера. `run(?array $argv = null, ?Output $output = null, ?Interaction $interaction = null): int` при необходимости вызывает `Application::boot()`, запускает консоль и в `finally` вызывает `Application::shutdown()`.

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

## Встроенные DX-команды

Пакет поставляет команды, которые регистрируются в `config/console.php` приложения:

- [`about`](../application-bindings/src/Console/Command/AboutCommand.php) — версия PHP и Renesans, окружение, рантайм, список установленных `renesans/*` пакетов, зарегистрированные провайдеры, включённые расширения и ключевые настройки (только безопасный whitelist ключей, без секретов), а также статус кэша конфигурации, если задан `console.config_cache.path`.
- [`route:list`](../application-bindings/src/Console/Command/RouteListCommand.php) — таблица маршрутов из `http.handler` (например, `Router`): метод, путь, имя (если роутер его хранит), handler. Для `Closure` выводится файл и строка. Опции `--method=GET`, `--path=/auth` (подстрока), `--name=...` (имя, а для роутеров без имён — путь/handler). Текущий `renesans/http` `Router` не хранит имена маршрутов, поэтому колонка `Name` появляется только у роутеров, которые возвращают её из `routes()`.
- [`make:controller`](../application-bindings/src/Console/Command/MakeControllerCommand.php), [`make:provider`](../application-bindings/src/Console/Command/MakeProviderCommand.php), [`make:middleware`](../application-bindings/src/Console/Command/MakeMiddlewareCommand.php), [`make:test`](../application-bindings/src/Console/Command/MakeTestCommand.php), [`make:request`](../application-bindings/src/Console/Command/MakeRequestCommand.php), [`make:command`](../application-bindings/src/Console/Command/MakeCommandCommand.php) — генерация классов по stub-шаблонам. Аргумент `name` поддерживает вложенные namespace (`Admin/UserController`), опции `--path=`, `--namespace=`, `--force`, `--dry-run`. Базовые каталоги и namespace читаются из конфигурации `console.generators.<тип>.path` и `console.generators.<тип>.namespace` (относительный путь считается от `Application::basePath()`), значения по умолчанию: `src/Controller` / `App\Controller`, `src/Provider` / `App\Provider`, `src/Http/Middleware` / `App\Http\Middleware`, `src/Http/Request` / `App\Http\Request`, `tests` / `Tests`, `src/Command` / `App\Command`. Существующий файл без `--force` не перезаписывается; `--dry-run` только показывает целевой путь.

Команды `config:cache` и `config:clear` работают с [`ConfigCache`](../config/README.md) и обычно размещаются в приложении (в skeleton — `App\Command\ConfigCacheCommand`, `App\Command\ConfigClearCommand`) с путём из `console.config_cache.path`: первая компилирует текущую конфигурацию и хэши исходников, вторая удаляет файл. При изменении `config/*.php` кэш автоматически считается устаревшим и не загружается.

## Интеграция

Пакет самостоятелен и не зависит от `renesans/application`. `ConsoleKernel` и Application-зависимые команды (`about`, `route:list`, `make:*`) вынесены в [`renesans/application-bindings`](../application-bindings/README.md). Ошибки пакета наследуют [`ConsoleException`](src/Exception/ConsoleException.php): `InvalidInputException`, `CommandNotFoundException`.

## Тесты

```bash
make test ARGS="--testsuite=Console"
docker compose exec -T php ./vendor/bin/phpunit packages/console/tests
```
