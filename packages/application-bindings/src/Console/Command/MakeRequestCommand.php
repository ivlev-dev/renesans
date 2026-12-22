<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console\Command;

use Renesans\Bindings\Console\Generator\AbstractGeneratorCommand;

final class MakeRequestCommand extends AbstractGeneratorCommand
{
    private const STUB = <<<'PHP'
<?php

declare(strict_types=1);

namespace {{ namespace }};

use Psr\Http\Message\ServerRequestInterface;

final class {{ class }}
{
    public function __construct(
        private readonly ServerRequestInterface $request,
    ) {
    }

    public function request(): ServerRequestInterface
    {
        return $this->request;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $body = $this->request->getParsedBody();

        if (is_array($body) && array_key_exists($key, $body)) {
            return $body[$key];
        }

        $query = $this->request->getQueryParams();

        return $query[$key] ?? $default;
    }
}

PHP;

    public function name(): string
    {
        return 'make:request';
    }

    public function description(): string
    {
        return 'Create a new HTTP request wrapper class';
    }

    protected function type(): string
    {
        return 'request';
    }

    protected function defaultPath(): string
    {
        return 'src/Http/Request';
    }

    protected function defaultNamespace(): string
    {
        return 'App\\Http\\Request';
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
