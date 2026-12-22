<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console\Command;

use Renesans\Bindings\Console\Generator\AbstractGeneratorCommand;

final class MakeCommandCommand extends AbstractGeneratorCommand
{
    private const STUB = <<<'PHP'
<?php

declare(strict_types=1);

namespace {{ namespace }};

use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\Output;

final class {{ class }} extends AbstractCommand
{
    public function name(): string
    {
        return '{{ command }}';
    }

    public function description(): string
    {
        return '{{ description }}';
    }

    public function configure(InputDefinition $definition): void
    {
    }

    public function execute(Input $input, Output $output): int
    {
        $output->writeln('{{ description }}');

        return 0;
    }
}

PHP;

    public function name(): string
    {
        return 'make:command';
    }

    public function description(): string
    {
        return 'Create a new console command class';
    }

    protected function type(): string
    {
        return 'command';
    }

    protected function defaultPath(): string
    {
        return 'src/Command';
    }

    protected function defaultNamespace(): string
    {
        return 'App\\Command';
    }

    protected function render(string $namespace, string $shortClass): string
    {
        $commandName = self::commandName($shortClass);

        return str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ command }}', '{{ description }}'],
            [$namespace, $shortClass, $commandName, 'The ' . $commandName . ' command'],
            self::STUB,
        );
    }

    private static function commandName(string $shortClass): string
    {
        $base = $shortClass;

        if (str_ends_with($base, 'Command') && strlen($base) > strlen('Command')) {
            $base = substr($base, 0, -strlen('Command'));
        }

        $words = preg_split('/(?=[A-Z])/', $base, -1, PREG_SPLIT_NO_EMPTY);

        if ($words === false || $words === []) {
            return strtolower($base);
        }

        return strtolower(implode(':', $words));
    }
}
