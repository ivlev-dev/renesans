<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability\Internal;

use Renesans\Application\Application;
use Renesans\Observability\Exception\ObservabilityException;
use Throwable;

/**
 * @internal
 */
final class InstrumentationFactory
{
    /**
     * @return array<string, mixed>
     */
    public static function instrumentationConfig(Application $app): array
    {
        $config = ConfigReader::config($app);
        $value = $config['instrumentation'] ?? null;

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new ObservabilityException("Configuration 'observability.instrumentation' must be an array");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $instrumentation
     * @return array{config: array<string, mixed>, class: string}|null
     */
    public static function enabledInstrumentationEntry(
        array $instrumentation,
        string $name,
        string $defaultClass,
    ): ?array {
        if (!array_key_exists($name, $instrumentation) || $instrumentation[$name] === null) {
            return null;
        }

        $value = $instrumentation[$name];

        if (!is_array($value)) {
            throw new ObservabilityException(sprintf(
                "Configuration 'observability.instrumentation.%s' must be an array",
                $name,
            ));
        }

        /** @var array<string, mixed> $value */
        $enabled = ConfigReader::boolOption(
            $value,
            'enabled',
            false,
            "observability.instrumentation.$name.enabled",
        );
        $class = ConfigReader::stringOption(
            $value,
            'class',
            $defaultClass,
            "observability.instrumentation.$name.class",
        );

        if (!$enabled) {
            return null;
        }

        if (!class_exists($class)) {
            throw new ObservabilityException(sprintf(
                "Observability instrumentation class '%s' for '%s' does not exist",
                $class,
                $name,
            ));
        }

        return ['config' => $value, 'class' => $class];
    }

    /**
     * @template T of object
     * @param array<string, mixed> $config
     * @param list<string> $keys
     * @param class-string<T> $expectedType
     * @param (callable(): ?object)|null $fallback
     * @return T
     */
    public static function resolveDependency(
        Application $app,
        array $config,
        array $keys,
        string $expectedType,
        string $domain,
        ?callable $fallback = null,
    ): object {
        $value = null;
        $configured = false;

        foreach ($keys as $key) {
            if (array_key_exists($key, $config) && $config[$key] !== null) {
                $value = $config[$key];
                $configured = true;
                break;
            }
        }

        if (!$configured) {
            $container = $app->getContainer();

            if ($container->isRegistered($expectedType)) {
                $value = $container->get($expectedType);
            } elseif ($fallback !== null) {
                $value = $fallback();
            }

            if ($value === null) {
                throw new ObservabilityException(sprintf(
                    "Observability %s instrumentation requires a configured or registered %s dependency",
                    $domain,
                    $expectedType,
                ));
            }
        } elseif (is_string($value)) {
            $id = trim($value);

            if ($id === '') {
                throw new ObservabilityException(sprintf(
                    "Configuration 'observability.instrumentation.%s' dependency service id must be non-empty",
                    $domain,
                ));
            }

            try {
                $value = $app->getContainer()->get($id);
            } catch (Throwable $error) {
                throw new ObservabilityException(
                    sprintf(
                        "Unable to resolve observability %s instrumentation dependency '%s': %s",
                        $domain,
                        $id,
                        $error->getMessage(),
                    ),
                    0,
                    $error,
                );
            }
        }

        if (!is_object($value) || !$value instanceof $expectedType) {
            throw new ObservabilityException(sprintf(
                'Observability %s instrumentation dependency must implement %s',
                $domain,
                $expectedType,
            ));
        }

        return $value;
    }

    /**
     * @param list<mixed> $arguments
     */
    public static function buildDecorator(
        Application $app,
        string $class,
        string $defaultClass,
        callable $defaultFactory,
        array $arguments,
    ): object {
        if ($class === $defaultClass) {
            return $defaultFactory();
        }

        $container = $app->getContainer();

        if ($container->isRegistered($class)) {
            try {
                $service = $container->get($class);
            } catch (Throwable $error) {
                throw new ObservabilityException(
                    sprintf("Unable to resolve observability instrumentation service '%s': %s", $class, $error->getMessage()),
                    0,
                    $error,
                );
            }

            if (!is_object($service)) {
                throw new ObservabilityException(sprintf(
                    "Observability instrumentation service '%s' must be an object",
                    $class,
                ));
            }

            return $service;
        }

        try {
            /** @var class-string $class */
            return new $class(...$arguments);
        } catch (Throwable $error) {
            throw new ObservabilityException(
                sprintf("Unable to create observability instrumentation '%s': %s", $class, $error->getMessage()),
                0,
                $error,
            );
        }
    }
}
