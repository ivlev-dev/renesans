<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console\Command;

use Renesans\Bindings\Console\Generator\AbstractGeneratorCommand;

final class MakeProviderCommand extends AbstractGeneratorCommand
{
    private const STUB = <<<'PHP'
<?php

declare(strict_types=1);

namespace {{ namespace }};

use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;

final class {{ class }} implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
    }

    public function boot(Application $app): void
    {
    }
}

PHP;

    public function name(): string
    {
        return 'make:provider';
    }

    public function description(): string
    {
        return 'Create a new service provider class';
    }

    protected function type(): string
    {
        return 'provider';
    }

    protected function defaultPath(): string
    {
        return 'src/Provider';
    }

    protected function defaultNamespace(): string
    {
        return 'App\\Provider';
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
