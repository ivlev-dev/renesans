<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\FileInspector;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class MaxSize implements ConstraintInterface
{
    private int $bytes;

    /**
     * @param int|string $maxSize Bytes or a human readable value such as "2M", "512KB"
     */
    public function __construct(
        public int|string $maxSize,
        public ?string $message = null,
    ) {
        $this->bytes = self::parseSize($maxSize);
    }

    public function maxBytes(): int
    {
        return $this->bytes;
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $info = FileInspector::inspect($value);
        if ($info === null || !FileInspector::isReady($info)) {
            $message = $context->message(
                'file',
                null,
                'This value must be a valid file.',
                ['value' => $value],
                $path,
            );
            $context->addViolation($path, $message, 'file', $value, self::class);

            return;
        }

        $size = $info['size'];
        if ($size === null) {
            $message = $context->message(
                'max_size',
                $this->message,
                'The file size could not be determined.',
                [
                    'value' => $value,
                    'size' => null,
                    'maxSize' => $this->maxSize,
                    'maxBytes' => $this->bytes,
                    'filename' => $info['filename'],
                ],
                $path,
            );
            $context->addViolation($path, $message, 'max_size', $value, self::class);

            return;
        }

        if ($size <= $this->bytes) {
            return;
        }

        $message = $context->message(
            'max_size',
            $this->message,
            'The file size must not exceed {{maxSize}}.',
            [
                'value' => $value,
                'size' => $size,
                'maxSize' => $this->maxSize,
                'maxBytes' => $this->bytes,
                'filename' => $info['filename'],
            ],
            $path,
        );
        $context->addViolation($path, $message, 'max_size', $value, self::class);
    }

    private static function parseSize(int|string $size): int
    {
        if (is_int($size)) {
            if ($size < 0) {
                throw new InvalidArgumentException('MaxSize must not be negative');
            }

            return $size;
        }

        if (preg_match('/\A\s*(\d+(?:\.\d+)?)\s*(b|kb?|mb?|gb?|tb?)?\s*\z/i', $size, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid MaxSize value: ' . $size);
        }

        $bytes = (float) $matches[1];
        $unit = strtolower($matches[2] ?? '');
        $multiplier = match ($unit) {
            '', 'b' => 1,
            'k', 'kb' => 1024,
            'm', 'mb' => 1024 ** 2,
            'g', 'gb' => 1024 ** 3,
            't', 'tb' => 1024 ** 4,
            default => throw new InvalidArgumentException('Invalid MaxSize unit: ' . $unit),
        };

        return (int) floor($bytes * $multiplier);
    }
}
