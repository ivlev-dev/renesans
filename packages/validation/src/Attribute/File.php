<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\FileInspector;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class File implements ConstraintInterface
{
    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $info = FileInspector::inspect($value);
        if ($info !== null && FileInspector::isReady($info)) {
            return;
        }

        $message = $context->message(
            'file',
            $this->message,
            'This value must be a valid file.',
            [
                'value' => $value,
                'filename' => $info['filename'] ?? null,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'file', $value, self::class);
    }
}
