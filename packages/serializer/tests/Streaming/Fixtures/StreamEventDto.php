<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Streaming\Fixtures;

use Renesans\Serializer\Attribute\SerializedName;

final class StreamEventDto
{
    public int $id;

    #[SerializedName('event_name')]
    public string $name;

    public ?string $note = null;
}
