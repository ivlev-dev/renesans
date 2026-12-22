<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console\Command;

use Closure;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionObject;
use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Exception\ConsoleException;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\Console\Table;
use Throwable;

final class RouteListCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'route:list';
    }

    public function description(): string
    {
        return 'List HTTP routes registered in the application router';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption(
            'method',
            null,
            InputOption::VALUE_REQUIRED,
            'Filter routes by HTTP method (for example GET or POST)',
        ));
        $definition->addOption(new InputOption(
            'path',
            null,
            InputOption::VALUE_REQUIRED,
            'Filter routes whose path contains the given substring',
        ));
        $definition->addOption(new InputOption(
            'name',
            null,
            InputOption::VALUE_REQUIRED,
            'Filter routes by name (or by path/handler when the router does not store route names)',
        ));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $methodFilter = $this->readFilter($input, 'method');
            $pathFilter = $this->readFilter($input, 'path');
            $nameFilter = $this->readFilter($input, 'name');

            $router = $this->resolveRouter();

            if ($router === null) {
                $output->writeln('No HTTP router is configured.');

                return 0;
            }

            $routes = $this->extractRoutes($router);
            $normalized = [];

            foreach ($routes as $route) {
                if (!is_array($route)) {
                    continue;
                }

                $method = isset($route['method']) && is_string($route['method']) ? strtoupper($route['method']) : '*';
                $path = isset($route['path']) && is_string($route['path']) ? $route['path'] : '';
                $name = isset($route['name']) && is_string($route['name']) && $route['name'] !== '' ? $route['name'] : null;
                $handler = $route['handler'] ?? null;
                $handlerLabel = $this->describeHandler($handler);

                if ($methodFilter !== null) {
                    $upperFilter = strtoupper($methodFilter);

                    if ($upperFilter !== '*' && $method !== $upperFilter && $method !== '*') {
                        continue;
                    }
                }

                if ($pathFilter !== null && !str_contains($path, $pathFilter)) {
                    continue;
                }

                if ($nameFilter !== null && !$this->matchesNameFilter($nameFilter, $name, $path, $handlerLabel)) {
                    continue;
                }

                $normalized[] = [
                    'method' => $method,
                    'path' => $path,
                    'name' => $name,
                    'handler' => $handlerLabel,
                ];
            }

            if ($routes === []) {
                $output->writeln('No routes defined.');

                return 0;
            }

            if ($normalized === []) {
                $output->writeln('No routes matched the given filters.');

                return 0;
            }

            $hasNames = false;

            foreach ($normalized as $route) {
                if ($route['name'] !== null) {
                    $hasNames = true;

                    break;
                }
            }

            $headers = ['Method', 'Path'];

            if ($hasNames) {
                $headers[] = 'Name';
            }

            $headers[] = 'Handler';
            $rows = [];

            foreach ($normalized as $route) {
                $row = [$route['method'], $route['path']];

                if ($hasNames) {
                    $row[] = $route['name'] ?? '-';
                }

                $row[] = $route['handler'];
                $rows[] = $row;
            }

            $output->writeln(sprintf('%d route(s)', count($rows)));
            (new Table($headers, $rows))->render($output);

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }

    private function resolveRouter(): ?object
    {
        $handler = $this->app->config('http.handler');

        if (is_object($handler) && !$handler instanceof Closure && $this->looksLikeRouter($handler)) {
            return $handler;
        }

        if (!is_string($handler) || trim($handler) === '') {
            return null;
        }

        $id = trim($handler);
        $container = $this->app->getContainer();

        if (!$container->isRegistered($id) && !class_exists($id)) {
            return null;
        }

        $resolved = $this->app->get($id);

        if (!is_object($resolved) || $resolved instanceof Closure) {
            return null;
        }

        return $this->looksLikeRouter($resolved) ? $resolved : null;
    }

    private function looksLikeRouter(object $candidate): bool
    {
        if (method_exists($candidate, 'routes')) {
            return true;
        }

        return (new ReflectionObject($candidate))->hasProperty('routes');
    }

    /**
     * @return array<mixed>
     */
    private function extractRoutes(object $router): array
    {
        if (method_exists($router, 'routes')) {
            $method = new ReflectionMethod($router, 'routes');

            if ($method->isStatic() || !$method->isPublic()) {
                throw new ConsoleException('Unable to read routes from the configured HTTP router.');
            }

            $routes = $method->invoke($router);
        } else {
            $reflection = new ReflectionObject($router);

            if (!$reflection->hasProperty('routes')) {
                throw new ConsoleException(sprintf(
                    'HTTP router %s does not expose its routes (neither a routes() method nor a routes property).',
                    $router::class,
                ));
            }

            $routes = $reflection->getProperty('routes')->getValue($router);
        }

        if (!is_array($routes)) {
            throw new ConsoleException('HTTP router routes must be an array.');
        }

        return $routes;
    }

    private function describeHandler(mixed $handler): string
    {
        if ($handler instanceof Closure) {
            $reflection = new ReflectionFunction($handler);
            $file = $reflection->getFileName();
            $line = $reflection->getStartLine();

            if (is_string($file) && $file !== '') {
                $basePath = $this->app->basePath() . DIRECTORY_SEPARATOR;

                if (str_starts_with($file, $basePath)) {
                    $file = substr($file, strlen($basePath));
                }

                return sprintf('Closure (%s:%d)', $file, $line !== false ? $line : 0);
            }

            return 'Closure';
        }

        if (is_array($handler) && count($handler) === 2) {
            $target = $handler[0] ?? null;
            $method = $handler[1] ?? null;

            if ((is_object($target) || is_string($target)) && is_string($method)) {
                $class = is_object($target) ? $target::class : $target;

                return $class . '::' . $method;
            }
        }

        if (is_object($handler)) {
            return $handler::class;
        }

        if (is_string($handler)) {
            return $handler;
        }

        return get_debug_type($handler);
    }

    private function matchesNameFilter(string $filter, ?string $name, string $path, string $handler): bool
    {
        if ($name !== null && stripos($name, $filter) !== false) {
            return true;
        }

        if (stripos($path, $filter) !== false) {
            return true;
        }

        return stripos($handler, $filter) !== false;
    }

    private function readFilter(Input $input, string $option): ?string
    {
        $value = $input->getOption($option);

        if ($value === null) {
            return null;
        }

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('Option --%s must be a non-empty string.', $option));
        }

        return trim($value);
    }
}
