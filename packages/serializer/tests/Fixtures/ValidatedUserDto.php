<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Length;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\Valid;

final class ValidatedUserDto
{
    #[Required]
    #[Length(min: 2, max: 50)]
    public string $name;

    #[Required]
    #[Email]
    public string $email;

    #[Valid]
    public ?AddressDto $address = null;
}
