<?php

declare(strict_types=1);

namespace Renesans\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvironmentTest extends TestCase
{
    public function testPhpVersionIs86(): void
    {
        self::assertStringStartsWith('8.6.', PHP_VERSION);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredExtensionsProvider(): iterable
    {
        $extensions = [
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

        foreach ($extensions as $extension) {
            yield $extension => [$extension];
        }
    }

    #[DataProvider('requiredExtensionsProvider')]
    public function testRequiredExtensionsAreLoaded(string $extension): void
    {
        self::assertTrue(extension_loaded($extension), "Расширение {$extension} не загружено");
    }

    public function testFiberIsAvailable(): void
    {
        self::assertTrue(class_exists(\Fiber::class));
    }
}
