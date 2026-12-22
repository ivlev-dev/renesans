<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console\Command;

use Renesans\Bindings\Console\Generator\AbstractGeneratorCommand;

final class MakeTestCommand extends AbstractGeneratorCommand
{
    private const STUB = <<<'PHP'
<?php

declare(strict_types=1);

namespace {{ namespace }};

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class {{ class }} extends TestCase
{
    #[Test]
    public function itWorks(): void
    {
        self::assertTrue(true);
    }
}

PHP;

    public function name(): string
    {
        return 'make:test';
    }

    public function description(): string
    {
        return 'Create a new PHPUnit test class';
    }

    protected function type(): string
    {
        return 'test';
    }

    protected function defaultPath(): string
    {
        return 'tests';
    }

    protected function defaultNamespace(): string
    {
        return 'Tests';
    }

    protected function render(string $namespace, string $shortClass): string
    {
        return str_replace(
            ['{{ namespace }}', '{{ class }}'],
            [$namespace, $shortClass],
            self::STUB,
        );
    }
}
