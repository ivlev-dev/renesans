<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Renesans\Orm\Exception\ProxyException;
use Throwable;
use UnitEnum;

final class ProxyGenerator
{
    /** @var array<string, string> */
    private static array $proxies = [];

    /**
     * @param list<string> $idProperties
     */
    public static function getProxyClass(string $entityClass, array $idProperties = []): string
    {
        $class = ltrim($entityClass, '\\');

        if (isset(self::$proxies[$class])) {
            return self::$proxies[$class];
        }

        if (!class_exists($class)) {
            throw new ProxyException("Entity class '{$class}' not found");
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isFinal()) {
            throw new ProxyException("Cannot generate lazy proxy for final entity '{$class}'");
        }

        if (!$reflection->isInstantiable() && !$reflection->isAbstract()) {
            throw new ProxyException("Cannot generate lazy proxy for '{$class}'");
        }

        if ($reflection->isAbstract()) {
            throw new ProxyException("Cannot generate lazy proxy for abstract entity '{$class}'");
        }

        $short = $reflection->getShortName();
        $safe = preg_replace('/[^A-Za-z0-9_]/', '_', $short) ?? $short;
        $proxyShort = 'Proxy_' . $safe . '_' . substr(sha1($class), 0, 10);
        $namespace = 'Renesans\\Orm\\Proxy';
        $proxyClass = $namespace . '\\' . $proxyShort;

        if (class_exists($proxyClass, false)) {
            self::$proxies[$class] = $proxyClass;

            return $proxyClass;
        }

        $idGetters = self::idGetterNames($idProperties);
        $methods = [];
        $overridden = 0;

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isFinal() || $method->isConstructor() || $method->isDestructor()) {
                continue;
            }

            $name = $method->getName();

            if (str_starts_with($name, '__')) {
                continue;
            }

            if ($method->returnsReference()) {
                continue;
            }

            if (self::hasUnsupportedDefault($method)) {
                continue;
            }

            $signature = self::methodSignature($method);
            $arguments = self::callArguments($method);
            $returnType = $method->getReturnType();
            $returnName = $returnType instanceof ReflectionNamedType ? strtolower($returnType->getName()) : null;

            if (in_array($name, $idGetters, true) && $method->getNumberOfRequiredParameters() === 0) {
                $body = '        return $this->renesansProxyId;';
            } else {
                $overridden++;

                if ($returnName === 'void' || $returnName === 'never') {
                    $body = "        \$this->renesansProxyInitialize();\n        parent::{$name}({$arguments});";
                } else {
                    $body = "        \$this->renesansProxyInitialize();\n\n        return parent::{$name}({$arguments});";
                }
            }

            $methods[] = "    public function {$signature}\n    {\n{$body}\n    }";
        }

        if ($overridden === 0) {
            throw new ProxyException("Entity '{$class}' has no overridable public methods for a lazy proxy");
        }

        $escapedClass = str_replace(['\\', "'"], ['\\\\', "\\'"], $class);

        $code = "namespace {$namespace};\n\n";
        $code .= "class {$proxyShort} extends \\{$class}\n{\n";
        $code .= "    private bool \$renesansProxyInitialized = false;\n\n";
        $code .= "    private bool \$renesansProxyInitializing = false;\n\n";
        $code .= "    private ?\\Renesans\\Orm\\EntityManager \$renesansProxyManager = null;\n\n";
        $code .= "    private mixed \$renesansProxyId = null;\n\n";
        $code .= "    public function renesansProxyGetId(): mixed\n    {\n        return \$this->renesansProxyId;\n    }\n\n";
        $code .= "    public function renesansProxyIsInitialized(): bool\n    {\n        return \$this->renesansProxyInitialized;\n    }\n\n";
        $code .= "    public function renesansProxySetManager(\\Renesans\\Orm\\EntityManager \$manager, mixed \$id): void\n    {\n        \$this->renesansProxyManager = \$manager;\n        \$this->renesansProxyId = \$id;\n    }\n\n";
        $code .= "    public function renesansProxyMarkInitialized(): void\n    {\n        \$this->renesansProxyInitialized = true;\n    }\n\n";
        $code .= "    private function renesansProxyInitialize(): void\n    {\n";
        $code .= "        if (\$this->renesansProxyInitialized || \$this->renesansProxyInitializing) {\n            return;\n        }\n\n";
        $code .= "        \$manager = \$this->renesansProxyManager;\n\n";
        $code .= "        if (\$manager === null) {\n            throw new \\Renesans\\Orm\\Exception\\ProxyException('Proxy manager is not initialized');\n        }\n\n";
        $code .= "        \$this->renesansProxyInitializing = true;\n\n";
        $code .= "        try {\n            \$manager->initializeProxy(\$this);\n        } finally {\n            \$this->renesansProxyInitializing = false;\n        }\n\n";
        $code .= "        if (!\$this->renesansProxyInitialized) {\n            \$this->renesansProxyInitialized = true;\n        }\n";
        $code .= "    }";

        if ($methods !== []) {
            $code .= "\n\n" . implode("\n\n", $methods);
        }

        $code .= "\n}\n";

        try {
            eval($code);
        } catch (Throwable $error) {
            throw new ProxyException("Failed to generate proxy for '{$class}': {$error->getMessage()}", 0, $error);
        }

        if (!class_exists($proxyClass, false)) {
            throw new ProxyException("Failed to generate proxy class for '{$class}'");
        }

        self::$proxies[$class] = $proxyClass;

        return $proxyClass;
    }

    /**
     * @param list<string> $idProperties
     * @return list<string>
     */
    private static function idGetterNames(array $idProperties): array
    {
        if (count($idProperties) !== 1) {
            return [];
        }

        $property = $idProperties[0];
        $studly = NamingStrategy::studly($property);

        return ['getId', 'get' . $studly, 'is' . $studly];
    }

    private static function hasUnsupportedDefault(ReflectionMethod $method): bool
    {
        foreach ($method->getParameters() as $parameter) {
            if (!$parameter->isDefaultValueAvailable()) {
                continue;
            }

            try {
                $default = $parameter->getDefaultValue();
            } catch (Throwable) {
                return true;
            }

            if (is_object($default) && !$default instanceof UnitEnum) {
                return true;
            }

            if (is_resource($default)) {
                return true;
            }
        }

        return false;
    }

    private static function methodSignature(ReflectionMethod $method): string
    {
        $parameters = [];

        foreach ($method->getParameters() as $parameter) {
            $parameters[] = self::parameterSignature($parameter);
        }

        $returnType = $method->getReturnType();
        $signature = $method->getName() . '(' . implode(', ', $parameters) . ')';

        if ($returnType !== null) {
            $signature .= ': ' . self::renderType($returnType);
        }

        return $signature;
    }

    private static function parameterSignature(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();
        $signature = '';

        if ($type !== null) {
            $signature .= self::renderType($type) . ' ';
        }

        if ($parameter->isPassedByReference()) {
            $signature .= '&';
        }

        if ($parameter->isVariadic()) {
            $signature .= '...';
        }

        $signature .= '$' . $parameter->getName();

        if (!$parameter->isVariadic() && $parameter->isOptional() && $parameter->isDefaultValueAvailable()) {
            $signature .= ' = ' . self::renderDefault($parameter);
        }

        return $signature;
    }

    private static function renderDefault(ReflectionParameter $parameter): string
    {
        try {
            $value = $parameter->getDefaultValue();
        } catch (Throwable) {
            return 'null';
        }

        if ($value instanceof UnitEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }

        return var_export($value, true);
    }

    private static function renderType(ReflectionType $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();
            $builtin = $type->isBuiltin() || in_array($name, ['self', 'static', 'parent', 'mixed', 'object', 'callable', 'iterable', 'array', 'string', 'int', 'float', 'bool', 'void', 'never', 'null', 'false', 'true'], true);
            $rendered = $builtin ? $name : '\\' . ltrim($name, '\\');

            if ($type->allowsNull() && $name !== 'mixed' && $name !== 'null' && $name !== 'void' && $name !== 'never') {
                return '?' . $rendered;
            }

            return $rendered;
        }

        if ($type instanceof ReflectionIntersectionType) {
            $parts = [];

            foreach ($type->getTypes() as $inner) {
                $parts[] = self::renderType($inner);
            }

            return implode('&', $parts);
        }

        if ($type instanceof ReflectionUnionType) {
            $parts = [];

            foreach ($type->getTypes() as $inner) {
                $rendered = self::renderType($inner);

                if ($inner instanceof ReflectionIntersectionType) {
                    $rendered = '(' . $rendered . ')';
                }

                $parts[] = $rendered;
            }

            return implode('|', $parts);
        }

        return '';
    }

    private static function callArguments(ReflectionMethod $method): string
    {
        $arguments = [];

        foreach ($method->getParameters() as $parameter) {
            $arguments[] = ($parameter->isVariadic() ? '...' : '') . '$' . $parameter->getName();
        }

        return implode(', ', $arguments);
    }
}
