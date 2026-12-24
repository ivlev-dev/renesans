<?php

declare(strict_types=1);

namespace Renesans\Queue;

use Closure;
use InvalidArgumentException;
use Renesans\Queue\Exception\InvalidJobException;
use Renesans\Queue\Exception\JobHandlerNotFoundException;
use ReflectionClass;

class HandlerRegistry implements HandlerResolverInterface
{
    /**
     * @var array<string, JobHandlerInterface|\Closure>
     */
    private array $handlers = [];

    /**
     * @var array<string, string>
     */
    private array $signatures = [];

    /**
     * @var array<string, list<string>>
     */
    private array $namesBySignature = [];

    /**
     * @var array<string, int>
     */
    private array $jobOrder = [];

    private int $nextJobOrder = 0;

    /**
     * @var array<string, string>
     */
    private array $labels = [];

    /**
     * @var array<string, ReflectionClass<object>|null>
     */
    private array $reflections = [];

    /**
     * @var array<string, bool>
     */
    private array $instantiable = [];

    /**
     * @var array<string, bool>
     */
    private array $isolated = [];

    public function __construct(
        private readonly bool $allowClassInstantiation = false,
    ) {
    }

    public function register(
        string $jobClass,
        JobHandlerInterface|callable $handler,
        ?string $label = null,
        bool $isolated = false,
    ): self {
        if (trim($jobClass) === '') {
            throw new InvalidArgumentException('Handler job class must not be empty');
        }

        if ($handler instanceof JobHandlerInterface) {
            $stored = $handler;
            $signature = 'handler:' . spl_object_id($handler);
        } else {
            $closure = Closure::fromCallable($handler);
            $stored = $closure;
            $signature = self::callableSignature($handler);
        }

        $this->jobOrder[$jobClass] ??= ++$this->nextJobOrder;
        $previous = $this->signatures[$jobClass] ?? null;

        if ($previous !== null) {
            $remaining = [];

            foreach ($this->namesBySignature[$previous] ?? [] as $name) {
                if ($name !== $jobClass) {
                    $remaining[] = $name;
                }
            }

            if ($remaining === []) {
                unset($this->namesBySignature[$previous]);
            } else {
                $this->namesBySignature[$previous] = $remaining;
            }
        }

        $this->handlers[$jobClass] = $stored;
        $this->signatures[$jobClass] = $signature;

        $names = $this->namesBySignature[$signature] ?? [];

        if (!in_array($jobClass, $names, true)) {
            $order = $this->jobOrder[$jobClass];
            $inserted = false;
            $updated = [];

            foreach ($names as $name) {
                if (!$inserted && $order < ($this->jobOrder[$name] ?? 0)) {
                    $updated[] = $jobClass;
                    $inserted = true;
                }

                $updated[] = $name;
            }

            if (!$inserted) {
                $updated[] = $jobClass;
            }

            $this->namesBySignature[$signature] = $updated;
        }

        $this->labels[$jobClass] = $label ?? $jobClass;
        $this->isolated[$jobClass] = $isolated;

        return $this;
    }

    public function isIsolated(string $jobClass): bool
    {
        return $this->isolated[$jobClass] ?? false;
    }

    public function has(string $jobClass): bool
    {
        return isset($this->handlers[$jobClass]);
    }

    public function resolve(string $jobClass): JobHandlerInterface|callable
    {
        if (isset($this->handlers[$jobClass])) {
            return $this->handlers[$jobClass];
        }

        if ($this->allowClassInstantiation) {
            if (isset($this->instantiable[$jobClass])) {
                if ($this->instantiable[$jobClass]) {
                    $instance = $this->reflections[$jobClass]?->newInstance();

                    if ($instance instanceof JobHandlerInterface) {
                        return $instance;
                    }
                }
            } elseif (class_exists($jobClass)) {
                $reflection = new ReflectionClass($jobClass);
                $this->reflections[$jobClass] = $reflection;
                $constructor = $reflection->getConstructor();
                $isInstantiable = $reflection->implementsInterface(JobHandlerInterface::class)
                    && $reflection->isInstantiable()
                    && ($constructor === null || $constructor->getNumberOfRequiredParameters() === 0);
                $this->instantiable[$jobClass] = $isInstantiable;

                if ($isInstantiable) {
                    $instance = $reflection->newInstance();

                    if ($instance instanceof JobHandlerInterface) {
                        return $instance;
                    }
                }
            }
        }

        throw new JobHandlerNotFoundException(sprintf('No handler registered for job "%s"', $jobClass));
    }

    public function label(string $jobClass): ?string
    {
        return $this->labels[$jobClass] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function labels(): array
    {
        return $this->labels;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->handlers);
    }

    public function nameFor(callable|JobHandlerInterface $handler): ?string
    {
        $signature = $handler instanceof JobHandlerInterface
            ? 'handler:' . spl_object_id($handler)
            : self::callableSignature($handler);

        return $this->namesBySignature[$signature][0] ?? null;
    }

    private static function callableSignature(callable $handler): string
    {
        if ($handler instanceof Closure) {
            return 'closure:' . spl_object_id($handler);
        }

        if (is_array($handler)) {
            $target = $handler[0];
            $method = $handler[1];

            if (is_object($target)) {
                return 'object:' . spl_object_id($target) . '::' . $method;
            }

            return 'class:' . $target . '::' . $method;
        }

        if (is_object($handler)) {
            return 'object:' . spl_object_id($handler) . '::__invoke';
        }

        if (is_string($handler)) {
            return 'function:' . $handler;
        }

        throw new InvalidJobException('Unsupported callable handler type');
    }
}
