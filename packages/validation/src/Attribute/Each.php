<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\Path;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Each implements ConstraintInterface
{
    /** @var list<ConstraintInterface> */
    private array $activeConstraints;

    private bool $validateNested;

    /**
     * @param array<int, mixed> $constraints
     */
    public function __construct(
        public array $constraints,
        public ?string $message = null,
    ) {
        if ($constraints === []) {
            throw new InvalidArgumentException('Each requires at least one constraint');
        }

        $active = [];
        $validateNested = false;

        foreach ($constraints as $constraint) {
            if (!$constraint instanceof ConstraintInterface) {
                throw new InvalidArgumentException('Each constraints must implement ConstraintInterface');
            }

            if ($constraint instanceof Valid) {
                $validateNested = true;

                continue;
            }

            $active[] = $constraint;
        }

        $this->activeConstraints = $active;
        $this->validateNested = $validateNested;
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (!is_iterable($value)) {
            $message = $context->message(
                'each',
                $this->message,
                'This value must be iterable.',
                ['value' => $value],
                $path,
            );
            $context->addViolation($path, $message, 'each', $value, self::class);

            return;
        }

        foreach ($value as $key => $item) {
            $elementPath = Path::append($path, $key);
            foreach ($this->activeConstraints as $constraint) {
                $constraint->validate($item, $elementPath, $context);
            }

            if ($this->validateNested) {
                $context->validateNested($item, $elementPath);
            }
        }
    }
}
