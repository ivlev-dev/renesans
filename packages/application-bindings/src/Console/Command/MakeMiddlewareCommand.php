<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console\Command;

use Renesans\Bindings\Console\Generator\AbstractGeneratorCommand;

final class MakeMiddlewareCommand extends AbstractGeneratorCommand
{
    private const STUB = <<<'PHP'
<?php

declare(strict_types=1);

namespace {{ namespace }};

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class {{ class }} implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request);
    }
}

PHP;

    public function name(): string
    {
        return 'make:middleware';
    }

    public function description(): string
    {
        return 'Create a new HTTP middleware class';
    }

    protected function type(): string
    {
        return 'middleware';
    }

    protected function defaultPath(): string
    {
        return 'src/Http/Middleware';
    }

    protected function defaultNamespace(): string
    {
        return 'App\\Http\\Middleware';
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
