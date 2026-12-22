<?php

declare(strict_types=1);

namespace Renesans\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EnvironmentTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function requiredExtensions(): array
    {
        return [
            'curl',
            'zip',
            'intl',
            'exif',
            'imagick',
            'gd',
            'pcntl',
            'posix',
            'inotify',
            'openssl',
            'mbstring',
        ];
    }

    private static function strictMode(): bool
    {
        $flag = \getenv('RENESANS_REQUIRE_EXTENSIONS');

        if ($flag !== false) {
            return self::isTruthy($flag);
        }

        $ci = \getenv('CI');

        return $ci !== false && self::isTruthy($ci);
    }

    private static function isTruthy(string $value): bool
    {
        return \in_array(\strtolower(\trim($value)), ['1', 'true', 'yes', 'on'], true);
    }

    #[Test]
    public function phpVersionIs86(): void
    {
        self::assertStringStartsWith('8.6.', \PHP_VERSION);
    }

    #[Test]
    public function requiredExtensionsAreLoaded(): void
    {
        $missing = \array_values(\array_filter(
            self::requiredExtensions(),
            static fn (string $extension): bool => !\extension_loaded($extension),
        ));

        if ($missing === []) {
            self::assertGreaterThan(0, \count(self::requiredExtensions()));

            return;
        }

        $message = \sprintf(
            'Не загружены обязательные расширения PHP: %s. Установите их или используйте docker-образ проекта.',
            \implode(', ', $missing),
        );

        if (self::strictMode()) {
            self::fail($message);
        }

        self::markTestSkipped(
            $message . ' Локально проверка пропущена (в CI или при RENESANS_REQUIRE_EXTENSIONS=1 она обязательна).',
        );
    }

    #[Test]
    public function fiberIsAvailable(): void
    {
        self::assertTrue(\class_exists(\Fiber::class));
    }
}
