<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\FileInspector;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Mimes implements ConstraintInterface
{
    /** @var list<string> */
    private array $allowed;

    /**
     * @param array<int, mixed>|string $mimes Extensions (jpg, pdf) or MIME types (image/png, image/*)
     */
    public function __construct(
        array|string $mimes,
        public ?string $message = null,
    ) {
        $list = is_string($mimes) ? [$mimes] : array_values($mimes);
        $allowed = [];

        foreach ($list as $mime) {
            if (!is_string($mime) || trim($mime) === '') {
                throw new InvalidArgumentException('Mimes requires non-empty type names');
            }

            $allowed[] = strtolower(trim($mime));
        }

        if ($allowed === []) {
            throw new InvalidArgumentException('Mimes requires at least one type');
        }

        $this->allowed = $allowed;
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $info = FileInspector::inspect($value);
        if ($info !== null && FileInspector::matchesMimes($info, $this->allowed)) {
            return;
        }

        $message = $context->message(
            'mimes',
            $this->message,
            'This value must be a file of type: {{mimes}}.',
            [
                'value' => $value,
                'mimes' => implode(', ', $this->allowed),
                'filename' => $info['filename'] ?? null,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'mimes', $value, self::class);
    }
}
