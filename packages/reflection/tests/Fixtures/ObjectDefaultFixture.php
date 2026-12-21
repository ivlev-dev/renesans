<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests\Fixtures;

final class ObjectDefaultFixture
{
    public function withObjectDefault(\stdClass $value = new \stdClass()): void
    {
    }
}
