<?php

declare(strict_types=1);

namespace Renesans\Bindings\Mailer\Internal;

use Renesans\Application\Application;
use Renesans\Mailer\Exception\MailerException;

/**
 * @internal
 */
final class ConfigReader
{
    /**
     * @return array<string, mixed>
     */
    public static function config(Application $app): array
    {
        $config = $app->getConfig();

        $mailer = $config->get('mailer');

        if ($mailer !== null) {
            if (!is_array($mailer)) {
                throw new MailerException("Configuration 'mailer' must be an array");
            }

            /** @var array<string, mixed> $mailer */
            return $mailer;
        }

        $mail = $config->get('mail');

        if ($mail !== null) {
            if (!is_array($mail)) {
                throw new MailerException("Configuration 'mail' must be an array");
            }

            /** @var array<string, mixed> $mail */
            return $mail;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function section(array $config, string $key): array
    {
        $value = $config[$key] ?? null;

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new MailerException(sprintf("Configuration 'mailer.%s' must be an array", $key));
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function requiredString(array $config, string $key, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            throw new MailerException(sprintf("Configuration '%s' is required", $path));
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new MailerException(sprintf("Configuration '%s' must be a non-empty string", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function stringOption(array $config, string $key, string $default, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new MailerException(sprintf("Configuration '%s' must be a non-empty string", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function nullableStringOption(array $config, string $key, string $path): ?string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        $value = $config[$key];

        if (!is_string($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be a string or null", $path));
        }

        return trim($value) === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fallback
     */
    public static function nullableStringOptionIn(
        array $config,
        array $fallback,
        string $key,
        string $path,
    ): ?string {
        $source = array_key_exists($key, $config) ? $config : $fallback;

        return self::nullableStringOption($source, $key, $path);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function boolOption(array $config, string $key, bool $default, string $path): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_bool($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be a boolean", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fallback
     */
    public static function boolOptionIn(
        array $config,
        array $fallback,
        string $key,
        bool $default,
        string $path,
    ): bool {
        $source = array_key_exists($key, $config) ? $config : $fallback;

        return self::boolOption($source, $key, $default, $path);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function intOption(array $config, string $key, int $default, string $path): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be an integer", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function nullableIntOption(array $config, string $key, string $path): ?int
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        $value = $config[$key];

        if (!is_int($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be an integer or null", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function floatOption(array $config, string $key, float $default, string $path): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !is_float($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be a number", $path));
        }

        return (float) $value;
    }
}
