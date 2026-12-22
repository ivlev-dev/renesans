<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests\Fixtures;

use Renesans\Validation\Attribute\Confirmed;
use Renesans\Validation\Attribute\Different;
use Renesans\Validation\Attribute\Each;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Exists;
use Renesans\Validation\Attribute\Groups;
use Renesans\Validation\Attribute\Length;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Nullable;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\RequiredIf;
use Renesans\Validation\Attribute\Same;
use Renesans\Validation\Attribute\Unique;
use Renesans\Validation\Attribute\Valid;
use Renesans\Validation\PresenceCheckerInterface;

final class RuleItem
{
    public function __construct(
        #[NotBlank]
        public ?string $name = null,
    ) {
    }
}

final class RuleOrder
{
    /**
     * @param list<RuleItem> $items
     * @param list<list<RuleItem>> $matrix
     * @param list<list<RuleItem>> $validItems
     */
    public function __construct(
        #[Each([new Valid()])]
        public array $items = [],
        #[Each([new Valid()])]
        public array $matrix = [],
        #[Valid]
        public array $validItems = [],
    ) {
    }
}

final class GroupedRuleItem
{
    public function __construct(
        #[Required]
        #[Groups('create')]
        public ?string $name = null,
        #[NotBlank]
        #[Groups('update')]
        public ?string $nickname = null,
    ) {
    }
}

final class GroupedRuleCollection
{
    /**
     * @param list<GroupedRuleItem> $items
     */
    public function __construct(
        #[Each([new Valid()])]
        public array $items = [],
    ) {
    }
}

final class ComparisonDto
{
    public function __construct(
        #[RequiredIf('role', 'admin')]
        public ?string $token = null,
        #[Confirmed]
        public ?string $password = null,
        public ?string $password_confirmation = null,
        #[Same('password')]
        public ?string $repeat = null,
        #[Different('email')]
        public ?string $backupEmail = null,
        public ?string $email = null,
        public string $role = 'user',
        #[Nullable]
        #[Required]
        #[Email]
        public ?string $optionalEmail = null,
    ) {
    }
}

final class ProfileWrapper
{
    public function __construct(
        #[Valid]
        public ?ComparisonDto $profile = null,
    ) {
    }
}

final class UserRecordDto
{
    public function __construct(
        #[Exists('users', 'email')]
        public ?string $email = null,
        #[Unique('users', 'email')]
        public ?string $newEmail = null,
        #[Unique('users', 'email', ignoreColumn: 'id', ignoreValueField: 'id')]
        public ?string $editEmail = null,
        public ?int $id = null,
    ) {
    }
}

final class MemoryPresenceChecker implements PresenceCheckerInterface
{
    /** @var list<array{resource: string, column: string, value: mixed, ignoreColumn: ?string, ignoreValue: mixed}> */
    public array $calls = [];

    /**
     * @param list<array{id: int, email: string}> $rows
     */
    public function __construct(private readonly array $rows)
    {
    }

    public function exists(
        string $resource,
        string $column,
        mixed $value,
        ?string $ignoreColumn = null,
        mixed $ignoreValue = null,
    ): bool {
        $this->calls[] = [
            'resource' => $resource,
            'column' => $column,
            'value' => $value,
            'ignoreColumn' => $ignoreColumn,
            'ignoreValue' => $ignoreValue,
        ];

        if ($resource !== 'users') {
            return false;
        }

        foreach ($this->rows as $row) {
            if ($column === 'email' && $row['email'] !== $value) {
                continue;
            }

            if ($ignoreColumn === 'id' && $row['id'] === $ignoreValue) {
                continue;
            }

            return true;
        }

        return false;
    }
}

final class TranslatedDto
{
    public function __construct(
        #[Required]
        #[Length(min: 3, max: 8)]
        public ?string $name = null,
        #[Email]
        public ?string $email = null,
        public ?int $id = null,
    ) {
    }
}
