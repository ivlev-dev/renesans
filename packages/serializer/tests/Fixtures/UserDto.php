<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use Renesans\Serializer\Attribute\CollectionOf;
use Renesans\Serializer\Attribute\Ignore;
use Renesans\Serializer\Attribute\SerializedName;

class UserDto
{
    public int $id;

    #[SerializedName('user_name')]
    public string $name;

    #[SerializedName('email_address')]
    public ?string $email = null;

    public bool $active = true;

    /** @var list<TagDto> */
    #[CollectionOf(TagDto::class)]
    public array $tags = [];

    public ?AddressDto $address = null;

    public ?StatusEnum $status = null;

    public ?PriorityEnum $priority = null;

    #[Ignore]
    public string $internal = 'secret';
}
