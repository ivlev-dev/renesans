<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\FileInspector;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Image implements ConstraintInterface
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
        if ($info !== null && FileInspector::isImage($info)) {
            return;
        }

        $message = $context->message(
            'image',
            $this->message,
            'This value must be a valid image.',
            [
                'value' => $value,
                'filename' => $info['filename'] ?? null,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'image', $value, self::class);
    }
}
