<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

final class FuzzRng
{
    private const array INTERESTING = [
        "\x00",
        "\r",
        "\n",
        "\t",
        ' ',
        ';',
        ',',
        '=',
        ':',
        '"',
        "'",
        '\\',
        '%',
        '/',
        '[',
        ']',
        '(',
        ')',
        '<',
        '>',
        '{',
        '}',
        '?',
        '#',
        '@',
        '-',
        '_',
        '.',
        '*',
        'A',
        '0',
        "\xFF",
    ];

    private int $state;

    public function __construct(int $seed)
    {
        $state = $seed & 0xFFFFFFFF;
        $this->state = $state === 0 ? 0x9E3779B9 : $state;
    }

    public function nextInt(int $min, int $max): int
    {
        $state = $this->state;
        $state ^= ($state << 13) & 0xFFFFFFFF;
        $state ^= $state >> 17;
        $state ^= ($state << 5) & 0xFFFFFFFF;
        $this->state = $state & 0xFFFFFFFF;

        return $min + ($this->state % ($max - $min + 1));
    }

    /**
     * @param list<string> $items
     */
    public function pick(array $items): string
    {
        return $items[$this->nextInt(0, count($items) - 1)];
    }

    public function byte(): string
    {
        return chr($this->nextInt(0, 255) & 0xFF);
    }

    /**
     * @param list<string> $corpus
     */
    public function mutate(string $input, array $corpus): string
    {
        $operations = $this->nextInt(1, 3);

        for ($operation = 0; $operation < $operations; $operation++) {
            $length = strlen($input);
            $choice = $this->nextInt(0, 9);

            if ($length === 0) {
                $choice = 6;
            }

            switch ($choice) {
                case 0:
                    $position = $this->nextInt(0, $length - 1);
                    $input[$position] = $this->byte();
                    break;
                case 1:
                    $position = $this->nextInt(0, $length);
                    $input = substr($input, 0, $position) . $this->byte() . substr($input, $position);
                    break;
                case 2:
                    $position = $this->nextInt(0, $length - 1);
                    $input = substr($input, 0, $position) . substr($input, $position + 1);
                    break;
                case 3:
                    $start = $this->nextInt(0, $length - 1);
                    $size = $this->nextInt(1, max(1, min(16, $length - $start)));
                    $input = substr($input, 0, $start) . substr($input, $start, $size) . substr($input, $start);
                    break;
                case 4:
                    $input = substr($input, 0, $this->nextInt(0, $length));
                    break;
                case 5:
                    $input .= $this->pick(self::INTERESTING);
                    break;
                case 6:
                    $input .= $this->pick($corpus);
                    break;
                case 7:
                    $input = $this->pick($corpus) . $input;
                    break;
                case 8:
                    $position = $this->nextInt(0, $length - 1);
                    $input = substr($input, 0, $position) . $this->pick(self::INTERESTING) . substr($input, $position + 1);
                    break;
                default:
                    $token = $this->pick($corpus);
                    $position = $this->nextInt(0, $length);
                    $input = substr($input, 0, $position) . $token . substr($input, $position);
                    break;
            }

            if (strlen($input) > 131072) {
                $input = substr($input, 0, 131072);
            }
        }

        return $input;
    }
}
