<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Groups
{
    /** @var list<string> */
    public array $groups;

    public function __construct(string ...$groups)
    {
        if ($groups === []) {
            throw new InvalidArgumentException('Groups requires at least one group name');
        }

        foreach ($groups as $group) {
            if ($group === '') {
                throw new InvalidArgumentException('Group name must not be empty');
            }
        }

        $this->groups = array_values($groups);
    }
}
