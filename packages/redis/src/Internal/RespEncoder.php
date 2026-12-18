<?php

declare(strict_types=1);

namespace Renesans\Redis\Internal;

final class RespEncoder
{
    /**
     * @param array<array-key, mixed> $args
     */
    public static function encodeCommand(string $name, array $args = []): string
    {
        if ($name === '') {
            throw new \InvalidArgumentException('Redis command name must not be empty');
        }

        $count = count($args);
        $encoded = '*' . ($count + 1) . "\r\n" . '$' . strlen($name) . "\r\n" . $name . "\r\n";

        foreach ($args as $arg) {
            if (is_string($arg)) {
                $value = $arg;
            } elseif (is_int($arg)) {
                $value = (string) $arg;
            } elseif (is_float($arg)) {
                if (!is_finite($arg)) {
                    throw new \InvalidArgumentException('Redis command arguments must be finite numbers');
                }

                $value = (string) $arg;
            } elseif (is_bool($arg)) {
                $value = $arg ? '1' : '0';
            } elseif ($arg === null) {
                throw new \InvalidArgumentException('Redis command arguments must not be null');
            } else {
                throw new \InvalidArgumentException(
                    sprintf('Unsupported Redis command argument type: %s', get_debug_type($arg)),
                );
            }

            $encoded .= '$' . strlen($value) . "\r\n" . $value . "\r\n";
        }

        return $encoded;
    }

    /**
     * @param array<array-key, mixed> $command
     */
    public static function encodeCommandList(array $command): string
    {
        if ($command === [] || !array_is_list($command)) {
            throw new \InvalidArgumentException('Pipeline command must be a non-empty list of arguments');
        }

        $name = $command[0];

        if (!is_string($name) || $name === '') {
            throw new \InvalidArgumentException('Pipeline command name must be a non-empty string');
        }

        $count = count($command);
        $encoded = '*' . $count . "\r\n" . '$' . strlen($name) . "\r\n" . $name . "\r\n";

        for ($index = 1; $index < $count; $index++) {
            $arg = $command[$index];

            if (is_string($arg)) {
                $value = $arg;
            } elseif (is_int($arg)) {
                $value = (string) $arg;
            } elseif (is_float($arg)) {
                if (!is_finite($arg)) {
                    throw new \InvalidArgumentException('Redis command arguments must be finite numbers');
                }

                $value = (string) $arg;
            } elseif (is_bool($arg)) {
                $value = $arg ? '1' : '0';
            } elseif ($arg === null) {
                throw new \InvalidArgumentException('Redis command arguments must not be null');
            } else {
                throw new \InvalidArgumentException(
                    sprintf('Unsupported Redis command argument type: %s', get_debug_type($arg)),
                );
            }

            $encoded .= '$' . strlen($value) . "\r\n" . $value . "\r\n";
        }

        return $encoded;
    }

    public static function encodeArgument(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new \InvalidArgumentException('Redis command arguments must be finite numbers');
            }

            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value === null) {
            throw new \InvalidArgumentException('Redis command arguments must not be null');
        }

        throw new \InvalidArgumentException(
            sprintf('Unsupported Redis command argument type: %s', get_debug_type($value)),
        );
    }
}
