<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

final class ExtendedUserDto extends UserDto
{
    public string $role = 'user';
}
