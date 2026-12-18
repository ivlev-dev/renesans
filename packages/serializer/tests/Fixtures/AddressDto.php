<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use Renesans\Validation\Attribute\Required;

final class AddressDto
{
    #[Required]
    public string $street;

    #[Required]
    public string $city;

    public ?string $postalCode = null;
}
