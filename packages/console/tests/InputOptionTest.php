<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\InputOption;

final class InputOptionTest extends TestCase
{
    #[Test]
    public function itExposesModeConstants(): void
    {
        self::assertSame(1, InputOption::VALUE_NONE);
        self::assertSame(2, InputOption::VALUE_REQUIRED);
        self::assertSame(4, InputOption::VALUE_OPTIONAL);
        self::assertSame(8, InputOption::VALUE_IS_ARRAY);
    }

    #[Test]
    public function itExposesValueNoneDefaultsAndGetters(): void
    {
        $option = new InputOption('verbose', 'v', InputOption::VALUE_NONE, 'Verbose output');

        self::assertSame('verbose', $option->getName());
        self::assertSame('v', $option->getShortcut());
        self::assertSame('Verbose output', $option->getDescription());
        self::assertFalse($option->getDefault());
        self::assertFalse($option->acceptValue());
        self::assertFalse($option->isValueRequired());
        self::assertFalse($option->isValueOptional());
        self::assertFalse($option->isArray());
        self::assertFalse($option->isValueRequiredOrOptional());
    }

    #[Test]
    public function itSupportsRequiredAndOptionalValues(): void
    {
        $required = new InputOption('name', 'n', InputOption::VALUE_REQUIRED, '', 'default');
        self::assertSame('default', $required->getDefault());
        self::assertTrue($required->acceptValue());
        self::assertTrue($required->isValueRequired());
        self::assertFalse($required->isValueOptional());
        self::assertFalse($required->isArray());
        self::assertTrue($required->isValueRequiredOrOptional());

        $optional = new InputOption('color', null, InputOption::VALUE_OPTIONAL, '', null);
        self::assertNull($optional->getShortcut());
        self::assertNull($optional->getDefault());
        self::assertTrue($optional->acceptValue());
        self::assertFalse($optional->isValueRequired());
        self::assertTrue($optional->isValueOptional());
        self::assertTrue($optional->isValueRequiredOrOptional());
    }

    #[Test]
    public function itSupportsArrayOptions(): void
    {
        $option = new InputOption('tag', 'T', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY);
        self::assertSame([], $option->getDefault());
        self::assertTrue($option->isArray());
        self::assertTrue($option->acceptValue());
        self::assertTrue($option->isValueRequired());
        self::assertTrue($option->isValueRequiredOrOptional());

        $optionalArray = new InputOption(
            'tag',
            null,
            InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY,
            '',
            ['a'],
        );
        self::assertSame(['a'], $optionalArray->getDefault());
        self::assertTrue($optionalArray->isValueOptional());
        self::assertTrue($optionalArray->isArray());
    }

    #[Test]
    public function itRejectsInvalidName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InputOption('Bad Name');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidShortcuts(): array
    {
        return [
            'empty' => [''],
            'two chars' => ['ab'],
            'symbol' => ['!'],
            'space' => [' '],
            'hyphen' => ['-'],
        ];
    }

    #[Test]
    #[DataProvider('invalidShortcuts')]
    public function itRejectsInvalidShortcut(string $shortcut): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InputOption('verbose', $shortcut);
    }

    #[Test]
    public function itAcceptsSingleAlphanumericShortcut(): void
    {
        $option = new InputOption('verbose', 'V');
        self::assertSame('V', $option->getShortcut());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidModes(): array
    {
        return [
            'zero' => [0],
            'none with required' => [InputOption::VALUE_NONE | InputOption::VALUE_REQUIRED],
            'none with optional' => [InputOption::VALUE_NONE | InputOption::VALUE_OPTIONAL],
            'none with array' => [InputOption::VALUE_NONE | InputOption::VALUE_IS_ARRAY],
            'required with optional' => [InputOption::VALUE_REQUIRED | InputOption::VALUE_OPTIONAL],
            'array alone' => [InputOption::VALUE_IS_ARRAY],
            'unknown bit' => [16],
        ];
    }

    #[Test]
    #[DataProvider('invalidModes')]
    public function itRejectsInvalidMode(int $mode): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InputOption('verbose', null, $mode);
    }

    #[Test]
    public function itRejectsNonArrayDefaultForArrayOption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InputOption(
            'tag',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            '',
            'not-array',
        );
    }

    #[Test]
    public function itRejectsNonScalarDefaultForValueOption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InputOption('name', null, InputOption::VALUE_REQUIRED, '', ['not-scalar']);
    }
}
