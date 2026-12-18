<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\TwoFactor\RecoveryCodeOptions;

final class RecoveryCodeOptionsTest extends TestCase
{
    #[Test]
    public function exposesAlphabetAndDefaults(): void
    {
        $options = new RecoveryCodeOptions();

        self::assertSame(32, strlen(RecoveryCodeOptions::ALPHABET));
        self::assertSame(10, $options->count);
        self::assertSame(10, $options->length);
        self::assertSame(2, $options->segments);
    }
}
