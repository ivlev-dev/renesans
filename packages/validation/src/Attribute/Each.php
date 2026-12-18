<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\MessageFormatter;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Each implements ConstraintInterface
{
    /** @var list<ConstraintInterface> */
    private array $activeConstraints;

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

        foreach ($constraints as $constraint) {
            if (!$constraint instanceof ConstraintInterface) {
                throw new InvalidArgumentException('Each constraints must implement ConstraintInterface');
            }

            if (!$constraint instanceof Valid) {
                $active[] = $constraint;
            }
        }

        $this->activeConstraints = $active;
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (!is_iterable($value)) {
            $message = MessageFormatter::format($this->message ?? 'This value must be iterable.', [
                'value' => $value,
            ]);
            $context->addViolation($path, $message, 'each', $value, self::class);

            return;
        }

        foreach ($value as $key => $item) {
            $elementPath = $path . '[' . (is_scalar($key) ? (string) $key : '') . ']';
            foreach ($this->activeConstraints as $constraint) {
                $constraint->validate($item, $elementPath, $context);
            }
        }
    }
}
