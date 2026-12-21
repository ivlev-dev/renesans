<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests\Fixtures;

use Renesans\Validation\Attribute\Exists;
use Renesans\Validation\Attribute\Unique;

final class DatabaseExistsUserDto
{
    public function __construct(
        #[Exists('users', 'email')]
        public ?string $email = null,
    ) {
    }
}

final class DatabaseUniqueUserDto
{
    public function __construct(
        public ?int $id = null,
        #[Unique('users', 'email', ignoreColumn: 'id', ignoreValueField: 'id')]
        public ?string $email = null,
    ) {
    }
}

final class DatabaseStaticIgnoreUserDto
{
    public function __construct(
        #[Unique('users', 'email', ignoreColumn: 'id', ignoreValue: 1)]
        public ?string $email = null,
    ) {
    }
}
