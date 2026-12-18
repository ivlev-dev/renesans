<?php

declare(strict_types=1);

namespace Renesans\Password\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Password\PasswordPolicyResult;

final class PasswordPolicyResultTest extends TestCase
{
    #[Test]
    public function emptyResultIsValid(): void
    {
        $result = new PasswordPolicyResult();

        self::assertTrue($result->isValid());
        self::assertSame([], $result->getErrors());
        self::assertNull($result->firstError());
        self::assertSame(0, $result->count());
    }

    #[Test]
    public function resultExposesErrorsInOrder(): void
    {
        $result = new PasswordPolicyResult(['first', 'second']);

        self::assertFalse($result->isValid());
        self::assertSame(['first', 'second'], $result->getErrors());
        self::assertSame('first', $result->firstError());
        self::assertSame(2, $result->count());
    }
}
