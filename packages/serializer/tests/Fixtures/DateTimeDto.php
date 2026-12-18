<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use DateTime;
use DateTimeImmutable;
use Renesans\Serializer\Attribute\DateTimeFormat;

final class DateTimeDto
{
    #[DateTimeFormat('Y-m-d')]
    public DateTimeImmutable $date;

    #[DateTimeFormat('d/m/Y H:i')]
    public DateTime $mutableDate;

    public DateTimeImmutable $timestamp;

    public ?DateTimeImmutable $optional = null;
}
