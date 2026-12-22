<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests\Fixtures;

use Attribute;
use Renesans\Validation\Attribute\Each;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Groups;
use Renesans\Validation\Attribute\Length;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Range;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\Valid;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

final class Address
{
    public function __construct(
        #[NotBlank]
        public string $street = '',
        #[Length(min: 2, max: 10)]
        public string $zip = '',
    ) {
    }
}

final class User
{
    public function __construct(
        #[Required]
        #[Length(min: 2, max: 50)]
        public ?string $name = null,
        #[Email]
        public ?string $email = null,
        #[Range(min: 0, max: 150)]
        public int|float|null $age = null,
        #[Valid]
        public ?Address $address = null,
    ) {
    }
}

final class RegistrationDto
{
    public function __construct(
        #[NotBlank]
        #[Length(min: 3, max: 20)]
        public string $username = '',
        #[Email]
        #[Length(max: 100)]
        public string $email = '',
        #[Required]
        #[Groups('registration')]
        public ?string $password = null,
        #[Length(min: 4, max: 4)]
        public string $code = '',
    ) {
    }
}

final class Item
{
    public function __construct(
        #[NotBlank]
        public string $name = '',
    ) {
    }
}

final class Items
{
    /**
     * @param list<Item> $items
     * @param list<string> $tags
     */
    public function __construct(
        #[Valid]
        public array $items = [],
        #[Each([new NotBlank(), new Length(min: 2, max: 5)])]
        public array $tags = [],
    ) {
    }
}

final class GroupedDto
{
    public function __construct(
        #[Required]
        #[Groups('create')]
        public ?string $name = null,
        #[NotBlank]
        #[Groups('update')]
        public ?string $nickname = null,
        #[Required]
        public ?string $always = null,
        #[NotBlank]
        #[Groups('create')]
        #[Groups('admin')]
        public ?string $repeated = null,
    ) {
    }
}

class BaseEntity
{
    public function __construct(
        #[Required]
        private ?string $id = null,
        #[NotBlank]
        protected string $label = '',
    ) {
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }
}

final class ChildEntity extends BaseEntity
{
    #[Required]
    public static ?string $ignored = null;

    public function __construct(
        ?string $id = null,
        string $label = '',
        #[Email]
        private ?string $contact = null,
    ) {
        parent::__construct($id, $label);
    }

    public function getContact(): ?string
    {
        return $this->contact;
    }
}

final class UninitializedDto
{
    #[NotBlank]
    public string $name;

    #[Required]
    public ?string $required;
}

final class CycleNode
{
    public function __construct(
        #[Required]
        public ?string $label = null,
        #[Valid]
        public ?self $next = null,
    ) {
    }
}

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class NotEqualTo implements ConstraintInterface
{
    public function __construct(
        public mixed $forbidden,
        public ?string $message = null,
    ) {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === $this->forbidden) {
            $context->addViolation(
                $path,
                $this->message ?? 'This value is forbidden.',
                'not_equal',
                $value,
                self::class,
            );
        }
    }
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class NoForbiddenName implements ConstraintInterface
{
    public function __construct(
        public string $forbidden,
    ) {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if (is_object($value) && isset($value->name) && $value->name === $this->forbidden) {
            $context->addViolation(
                $path,
                'Object name "' . $this->forbidden . '" is forbidden.',
                'no_forbidden_name',
                $value,
                self::class,
            );
        }
    }
}

#[NoForbiddenName('reserved')]
#[NoForbiddenName('root')]
final class ClassLevelDto
{
    public function __construct(
        #[NotBlank]
        public string $name = '',
        #[NotEqualTo('admin')]
        #[NotEqualTo('superuser', message: 'Role is not allowed.')]
        public ?string $role = null,
    ) {
    }
}
