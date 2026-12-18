<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\InputArgument;

final class InputArgumentTest extends TestCase
{
    #[Test]
    public function itExposesDefaultsAndGetters(): void
    {
        $argument = new InputArgument('name', 'The name');

        self::assertSame('name', $argument->getName());
        self::assertSame('The name', $argument->getDescription());
        self::assertFalse($argument->isRequired());
        self::assertNull($argument->getDefault());
        self::assertFalse($argument->isArray());
    }

    #[Test]
    public function itSupportsRequiredScalarAndArrayArguments(): void
    {
        $required = new InputArgument('name', '', true);
        self::assertTrue($required->isRequired());
        self::assertNull($required->getDefault());

        $scalar = new InputArgument('name', '', false, 'world');
        self::assertSame('world', $scalar->getDefault());

        $array = new InputArgument('files', '', false, null, true);
        self::assertTrue($array->isArray());
        self::assertSame([], $array->getDefault());

        $arrayWithDefault = new InputArgument('files', '', false, ['a', 'b'], true);
        self::assertSame(['a', 'b'], $arrayWithDefault->getDefault());
    }

    #[Test]
    public function itAcceptsDigitsUnderscoresAndHyphensAfterFirstLetter(): void
    {
        $argument = new InputArgument('arg_1-name');
        self::assertSame('arg_1-name', $argument->getName());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidNames(): array
    {
        return [
            'empty' => [''],
            'uppercase' => ['Name'],
            'starts with digit' => ['1name'],
            'starts with hyphen' => ['-name'],
            'space' => ['na me'],
            'symbol' => ['name!'],
        ];
    }

    #[Test]
    #[DataProvider('invalidNames')]
    public function itRejectsInvalidNames(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InputArgument($name);
    }

    #[Test]
    public function itRejectsRequiredArgumentWithDefault(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InputArgument('name', '', true, 'value');
    }

    #[Test]
    public function itRejectsNonArrayDefaultForArrayArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InputArgument('files', '', false, 'not-array', true);
    }
}
