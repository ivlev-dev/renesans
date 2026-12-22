<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console\Command;

use Renesans\Bindings\Console\Generator\AbstractGeneratorCommand;

final class MakeControllerCommand extends AbstractGeneratorCommand
{
    private const STUB = <<<'PHP'
<?php

declare(strict_types=1);

namespace {{ namespace }};

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;

final class {{ class }}
{
    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], 'OK');
    }
}

PHP;

    public function name(): string
    {
        return 'make:controller';
    }

    public function description(): string
    {
        return 'Create a new controller class';
    }

    protected function type(): string
    {
        return 'controller';
    }

    protected function defaultPath(): string
    {
        return 'src/Controller';
    }

    protected function defaultNamespace(): string
    {
        return 'App\\Controller';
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
